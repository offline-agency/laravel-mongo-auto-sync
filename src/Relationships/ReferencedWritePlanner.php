<?php

namespace OfflineAgency\MongoAutoSync\Relationships;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Http\Request;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Validates the payload of a referenced (HasOne / HasMany) relationship and turns it into a ReferencedWritePlan,
 * with reads only. A child is identified only among the children the parent holds through its declared relation
 * (connection and global scopes included), so a payload can never update or re-parent another parent's child;
 * the foreign key comes from the relationship configuration, never from the payload.
 */
final class ReferencedWritePlanner
{
    /**
     * A payload id that also names the child stored with the integer of its digits.
     */
    private const INTEGER_ID = '/^-?[1-9][0-9]*$|^0$/';

    /**
     * @param  array<string, mixed>  $relation  the relationship configuration ($mongoRelation entry)
     * @param  list<object|null>  $documents  the payload documents (SyncHelper::payloadDocuments())
     * @param  bool  $withDeletes  whether the plan lists the children the payload leaves out (false: the preflight,
     *                             and a write that keeps them; only the children the payload names are read then)
     *
     * @throws InvalidConfigurationException
     * @throws InvalidRequestException
     */
    public static function plan(MDModel $parent, string $method, array $relation, array $documents, bool $withDeletes = true): ReferencedWritePlan
    {
        [$childClass, $foreignKey, $localKey, $instance] = self::relationship($parent, $method, $relation);
        $isHasOne = $instance instanceof HasOne;
        $clientIds = self::clientIds($method, $relation);

        // every condition of the declared relation (foreign key, local key, extra wheres, sort, limit, skip,
        // collation / let) and the child's global scopes, on the connection of the parent (a child model sharing the
        // parent model's connection follows a parent stored elsewhere, see SyncContext::targetModel()); a new
        // parent owns no child yet
        $childModel = SyncContext::targetModel($parent::class, SyncContext::connectionName($parent), $childClass);
        $owner = $parent->exists ? self::relationQuery($childModel, $instance) : null;
        $documents = array_values(array_filter($documents, fn (?object $document) => $document !== null));
        // the whole relation when the deletes are needed, for the cardinality of a HasOne, when the relation
        // selects a window (limit / skip) and when the read path of the child model may reshape what get() returns
        // (IdBatch::readPathReason()): a filter on the ids would change which children the relation holds;
        // otherwise only the children the payload names
        $children = $owner === null ? [] : (($withDeletes || $isHasOne || self::isShaped($owner) || IdBatch::readPathReason($owner) !== null)
            ? self::children(clone $owner)
            : self::childrenNamed($owner, $method, $documents));
        if ($isHasOne && count($children) > 1) {
            throw new ReferencedConflictException("Relationship '{$method}' holds more than one document for this parent: resolve the duplicates before writing it.");
        }
        // by the id with its stored type: the integer 7 and the string "7" are two children
        $childrenById = [];
        foreach ($children as $child) {
            $childrenById[SyncHelper::idKey(SyncHelper::storedKey($child))] = $child;
        }

        $writable = self::writableFields(new $childClass, $foreignKey);
        if ($isHasOne && count($documents) > 1) {
            throw new InvalidRequestException("Relationship '{$method}' holds at most one document.");
        }

        $creates = [];
        $updates = [];
        $retained = [];
        $createdIds = [];
        foreach ($documents as $document) {
            $attributes = self::attributes($document);
            $id = self::id($method, $attributes);
            $revision = self::revision($method, $attributes);
            unset($attributes['id'], $attributes['_id'], $attributes[MDModel::SYNC_REVISION]);

            foreach (array_keys($attributes) as $field) {
                if (! in_array($field, $writable, true)) {
                    throw new InvalidRequestException('Field '.self::quotedKey($field)." is not writable in relationship '{$method}'.");
                }
            }

            $stored = $id === null ? null : self::storedChild($method, $childrenById, $id);
            $storedId = $stored === null ? null : SyncHelper::idKey(SyncHelper::storedKey($stored));
            if (($storedId !== null && isset($retained[$storedId])) || isset($createdIds[$id])) {
                throw new InvalidRequestException("Duplicate referenced document in relationship '{$method}'.");
            }
            if ($id === null || ($clientIds && $stored === null)) {
                // the child's own full-request contract, checked before anything is written
                SyncContext::targetModel($parent::class, SyncContext::connectionName($parent), $childClass)->assertFullRequestIsValid(new Request($attributes));
                if ($id !== null) {
                    self::assertClientIdIsFree($method, $childModel, $id);
                    $createdIds[$id] = true;
                }
                $creates[] = ['id' => $id, 'attributes' => $attributes];

                continue;
            }
            // the same message for an unknown id and for another parent's child: no existence oracle
            $child = $stored ?? throw new InvalidRequestException("Referenced document not found in relationship '{$method}'.");
            if ($revision !== null && self::storedRevision($child) !== $revision) {
                throw ReferencedConflictException::changedByAnotherRequest($method);
            }
            $child->assertFullRequestIsValid(new Request($attributes));
            $retained[(string) $storedId] = true;
            $updates[] = ['child' => $child, 'attributes' => $attributes, 'revision' => $revision];
        }

        $deletes = $withDeletes ? array_values(array_filter($children, fn (MDModel $child) => ! isset($retained[SyncHelper::idKey(SyncHelper::storedKey($child))]))) : [];

        return new ReferencedWritePlan($method, $childClass, SyncContext::connectionName($childModel), $foreignKey, $localKey, $creates, $updates, $deletes, $owner);
    }

    /**
     * A relationship with a custom local key (books.ref_owner_code = owner.code) identifies the children by that
     * value. Children are planned again after the parent is saved, so a parent whose local key became another
     * parent's value would adopt (and delete or overwrite) that parent's children, and orphan its own. Before
     * anything is written: a stored parent cannot change the local key, and a new parent cannot take a value that
     * another parent, or an existing child, already uses.
     *
     * @param  array<string, mixed>  $relation
     * @param  mixed  $next  the local key value the parent will hold after the write
     *
     * @throws InvalidConfigurationException
     * @throws InvalidRequestException
     */
    public static function assertStableLocalKey(MDModel $parent, string $method, array $relation, mixed $next): void
    {
        [$childClass, $foreignKey, $localKey] = self::relationship($parent, $method, $relation);
        if ($localKey === 'id' || $localKey === $parent->getKeyName()) {
            return;
        }

        if ($parent->exists) {
            if (SyncHelper::toString($parent->getAttribute($localKey)) !== SyncHelper::toString($next)) {
                throw new InvalidRequestException("The local key '{$localKey}' of relationship '{$method}' cannot change once the document is stored: it would move the relationship to other documents.");
            }

            return;
        }
        if ($next === null || $next === '') {
            return;
        }

        $childModel = SyncContext::targetModel($parent::class, SyncContext::connectionName($parent), $childClass);
        if ($parent->newQuery()->where($localKey, $next)->exists() || $childModel->newQuery()->where($foreignKey, $next)->exists()) {
            throw new InvalidRequestException("The local key '{$localKey}' of relationship '{$method}' is already used: a new document cannot take over existing children.");
        }
    }

    /**
     * Every child the parent owns now through the declared relation, as deletes (destroyWithSync with
     * onParentDelete = delete): no payload, no cardinality check, so legacy HasOne duplicates are deleted too.
     *
     * @param  array<string, mixed>  $relation
     *
     * @throws InvalidConfigurationException
     */
    public static function owned(MDModel $parent, string $method, array $relation): ReferencedWritePlan
    {
        [$childClass, $foreignKey, $localKey, $instance] = self::relationship($parent, $method, $relation);
        $childModel = SyncContext::targetModel($parent::class, SyncContext::connectionName($parent), $childClass);
        $owner = $parent->exists ? self::relationQuery($childModel, $instance) : null;
        $children = $owner === null ? [] : self::children(clone $owner);

        return new ReferencedWritePlan($method, $childClass, SyncContext::connectionName($childModel), $foreignKey, $localKey, [], [], $children, $owner);
    }

    /**
     * The declared relation as a query of $childModel (the connection of the parent): its conditions and the child's
     * global scopes, and its shape (sort, limit, skip) and filter options (collation, let), so the children read
     * are exactly those the relation holds.
     *
     * @param  HasOneOrMany<Model, Model, mixed>  $instance
     * @return EloquentBuilder<MDModel>
     */
    private static function relationQuery(MDModel $childModel, HasOneOrMany $instance): EloquentBuilder
    {
        $relation = $instance->getQuery();
        $owner = $childModel->newQuery()->mergeConstraintsFrom($relation);
        $from = $relation->getQuery();
        $to = $owner->getQuery();
        $to->orders = $from->orders;
        $to->limit = $from->limit;
        $to->offset = $from->offset;
        if ($from instanceof MongoQueryBuilder && $to instanceof MongoQueryBuilder) {
            $to->options = $from->options;
        }

        // the child's global scopes applied once, into the query itself: the paging they add (skip, limit) is then
        // part of the window, and conditions() can remove it from an exact-key check instead of the scopes
        // adding it back when the check runs
        return SyncHelper::scopedOnce($owner);
    }

    /**
     * Whether the relation selects a window of the matching children (limit / skip): its membership cannot be
     * checked by adding a condition to it, nor reproduced by the filter of a write.
     *
     * @param  EloquentBuilder<MDModel>  $owner
     *
     * @internal
     */
    public static function isShaped(EloquentBuilder $owner): bool
    {
        $query = $owner->getQuery();
        $options = $query instanceof MongoQueryBuilder ? $query->options : [];

        return $query->limit !== null || ($query->offset ?? 0) > 0 || isset($options['limit']) || ($options['skip'] ?? 0) > 0;
    }

    /**
     * Whether $child is still a child the relation holds ($owner) and still matches $constraint (the owner with
     * the conditions of the write, a revision): one read, or two when the relation selects a window.
     *
     * @param  EloquentBuilder<MDModel>  $owner
     * @param  EloquentBuilder<MDModel>  $constraint
     *
     * @internal
     */
    public static function holds(EloquentBuilder $owner, EloquentBuilder $constraint, MDModel $child): bool
    {
        $key = SyncHelper::exactKey($child);
        if ($key === null || ! self::inWindow($owner, $key)) {
            return false;
        }

        return SyncHelper::whereExactKeys(self::conditions($constraint), [$key])->exists();
    }

    /**
     * The child of the relation stored with the key $id (an ObjectId string), or null.
     *
     * @param  EloquentBuilder<MDModel>  $owner
     *
     * @internal
     */
    public static function heldChild(EloquentBuilder $owner, string $id): ?MDModel
    {
        $child = self::conditions($owner)->whereKey($id)->first();
        $key = $child instanceof MDModel ? SyncHelper::exactKey($child) : null;

        return $child instanceof MDModel && $key !== null && self::inWindow($owner, $key) ? $child : null;
    }

    /**
     * Whether the window of a relation with a limit / skip holds the child stored with $key (always true for a
     * relation without one: its conditions alone decide).
     *
     * @param  EloquentBuilder<MDModel>  $owner
     */
    private static function inWindow(EloquentBuilder $owner, int|string|ObjectId $key): bool
    {
        if (! self::isShaped($owner)) {
            return true;
        }
        foreach (self::children(clone $owner) as $held) {
            $heldKey = SyncHelper::exactKey($held);
            if ($heldKey !== null && SyncHelper::isFormOf($heldKey, $key, exact: true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The conditions of a relation query without its window (sort, limit, skip: on the builder or as options), for a
     * filter on one child; its membership of the window is checked separately (inWindow()).
     *
     * @param  EloquentBuilder<MDModel>  $query
     * @return EloquentBuilder<MDModel>
     */
    private static function conditions(EloquentBuilder $query): EloquentBuilder
    {
        $conditions = clone $query;
        $base = $conditions->getQuery();
        $base->limit = null;
        $base->offset = null;
        $base->orders = null;
        if ($base instanceof MongoQueryBuilder) {
            $base->options = array_diff_key($base->options, array_flip(['limit', 'skip', 'sort']));
        }

        return $conditions;
    }

    /**
     * @param  EloquentBuilder<MDModel>  $query
     * @return list<MDModel>
     */
    private static function children(EloquentBuilder $query): array
    {
        return array_values(array_filter($query->get()->all(), fn ($child) => $child instanceof MDModel));
    }

    /**
     * The children of the relation that the payload documents name by id (both stored forms of an ObjectId string,
     * and the integer of an integer string): no read when the payload names none. The ids are read in chunks
     * (IdBatch::chunks(): a bounded command whatever the size of the payload), each in its stored forms once.
     *
     * @param  EloquentBuilder<MDModel>  $owner
     * @param  list<object>  $documents
     * @return list<MDModel>
     *
     * @throws InvalidRequestException
     */
    private static function childrenNamed(EloquentBuilder $owner, string $method, array $documents): array
    {
        $ids = [];
        foreach ($documents as $document) {
            $id = self::id($method, self::attributes($document));
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        $children = [];
        foreach (IdBatch::chunks(SyncHelper::uniqueIds($ids)) as $chunk) {
            $forms = [];
            foreach ($chunk as $id) {
                foreach (SyncHelper::idVariants($id) as $form) {
                    $forms[$form instanceof ObjectId ? 'oid:'.$form : SyncHelper::idKey($form)] = $form;
                }
                if (preg_match(self::INTEGER_ID, (string) $id) === 1) {
                    $forms['int:'.(int) $id] = (int) $id;
                }
            }
            $query = clone $owner;
            $query->getQuery()->wheres[] = ['type' => 'raw', 'sql' => ['_id' => ['$in' => array_values($forms)]], 'boolean' => 'and'];
            array_push($children, ...self::children($query));
        }

        return $children;
    }

    /**
     * The 'clientIds' option of a relationship (default false): new children may carry an id chosen by the client, so
     * a retried request finds the children it already created instead of creating them again.
     *
     * @param  array<string, mixed>  $relation
     *
     * @throws InvalidConfigurationException
     */
    private static function clientIds(string $method, array $relation): bool
    {
        $clientIds = $relation['clientIds'] ?? false;
        if (! is_bool($clientIds)) {
            throw new InvalidConfigurationException("The clientIds option of relationship '{$method}' must be a boolean.");
        }

        return $clientIds;
    }

    /**
     * A client id must be an ObjectId that no document of the child collection holds yet (soft-deleted ones and those
     * other global scopes hide included). With 'clientIds' an id therefore reveals whether a child exists.
     *
     * @throws InvalidRequestException
     * @throws ReferencedConflictException
     */
    private static function assertClientIdIsFree(string $method, MDModel $childModel, string $id): void
    {
        if (preg_match('/^[0-9a-f]{24}$/i', $id) !== 1) {
            throw new InvalidRequestException("Invalid id in relationship '{$method}': expected an ObjectId string.");
        }
        if ($childModel->newQueryWithoutScopes()->whereKey($id)->exists()) {
            throw ReferencedConflictException::idInUse($method);
        }
    }

    /**
     * @param  array<string, mixed>  $relation
     * @return array{class-string<MDModel>, string, string, HasOneOrMany<Model, Model, mixed>}
     *
     * @throws InvalidConfigurationException
     */
    private static function relationship(MDModel $parent, string $method, array $relation): array
    {
        $childClass = $relation['model'] ?? null;
        $foreignKey = $relation['foreignKey'] ?? null;
        $localKey = $relation['localKey'] ?? 'id';
        $instance = method_exists($parent, $method) ? $parent->$method() : null;

        if (! is_string($childClass) || ! is_subclass_of($childClass, MDModel::class)) {
            throw new InvalidConfigurationException("The model of relationship '{$method}' must extend ".MDModel::class.'.');
        }
        if (! is_string($foreignKey) || $foreignKey === '' || ! is_string($localKey)) {
            throw new InvalidConfigurationException("Relationship '{$method}' must declare its foreignKey.");
        }
        if (! $instance instanceof HasOneOrMany || $instance->getForeignKeyName() !== $foreignKey || $instance->getLocalKeyName() !== $localKey || ! $instance->getRelated() instanceof $childClass) {
            throw new InvalidConfigurationException("Relationship '{$method}' must be a hasOne/hasMany of {$childClass} on '{$foreignKey}'.");
        }
        self::assertKeyedById($method, $instance->getRelated());

        return [$childClass, $foreignKey, $localKey, $instance];
    }

    /**
     * A referenced child is found, owned and written by its _id (the payload id, the ownership filter of its writes,
     * the cascade of its parent's delete): a child model with another primary key (a custom string key such as
     * 'code') would be read by one field and written by another, so its relationship is rejected before anything
     * is read or written. 'id' is laravel-mongodb's alias of _id.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    public static function assertKeyedById(string $method, Model $child): void
    {
        $key = $child->getKeyName();
        if ($key !== '_id' && $key !== 'id') {
            throw new InvalidConfigurationException("Relationship '{$method}' needs a child model keyed by _id: ".$child::class." uses the primary key '{$key}'.");
        }
    }

    /**
     * The fields a payload may write: the child's items and relationships, never its foreign key.
     *
     * @return list<string>
     */
    private static function writableFields(MDModel $child, string $foreignKey): array
    {
        $fields = array_merge(array_keys($child->getItems()), array_keys($child->getMongoRelation()));

        return array_values(array_filter($fields, fn (string $field) => $field !== $foreignKey));
    }

    /**
     * The document as nested arrays (stdClass values are not accepted by a Request).
     *
     * @return array<string, mixed>
     */
    private static function attributes(object $document): array
    {
        $attributes = json_decode((string) json_encode($document), true);

        return SyncHelper::attributes(is_array($attributes) ? $attributes : []);
    }

    /**
     * The revision a document of an existing child was read at (MDModel::SYNC_REVISION), or null when the payload
     * sends none: the child is then written whatever its revision (last write wins).
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidRequestException
     */
    private static function revision(string $method, array $attributes): ?int
    {
        if (! array_key_exists(MDModel::SYNC_REVISION, $attributes)) {
            return null;
        }
        $revision = $attributes[MDModel::SYNC_REVISION];
        if (! is_int($revision) || $revision < 0) {
            throw new InvalidRequestException('Invalid '.MDModel::SYNC_REVISION." in relationship '{$method}': expected a non-negative integer.");
        }

        return $revision;
    }

    /**
     * The stored revision of a child: 0 for a document written before revisions existed.
     */
    public static function storedRevision(MDModel $child): int
    {
        $revision = $child->getAttribute(MDModel::SYNC_REVISION);

        return is_int($revision) ? $revision : 0;
    }

    /**
     * The stored child a payload id names. Ids are sent as strings: "7" names the child stored with the string
     * "7" or with the integer 7, and is rejected when both exist.
     *
     * @param  array<string, MDModel>  $childrenById  by SyncHelper::idKey() of their stored id
     *
     * @throws InvalidRequestException
     */
    private static function storedChild(string $method, array $childrenById, string $id): ?MDModel
    {
        $asString = $childrenById[SyncHelper::idKey($id)] ?? null;
        $asInteger = preg_match(self::INTEGER_ID, $id) === 1 ? ($childrenById[SyncHelper::idKey((int) $id)] ?? null) : null;
        if ($asString !== null && $asInteger !== null) {
            throw new InvalidRequestException("Ambiguous id in relationship '{$method}': it matches an integer id and a string id.");
        }

        return $asString ?? $asInteger;
    }

    /**
     * The child id of a document, from id or _id (plain strings, see SyncHelper::assertSafeRefIds()).
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidRequestException
     */
    private static function id(string $method, array $attributes): ?string
    {
        $ids = [];
        foreach (['id', '_id'] as $key) {
            $value = $attributes[$key] ?? null;
            if ($value === null) {
                continue;
            }
            if (! is_string($value) || $value === '') {
                throw new InvalidRequestException("Invalid {$key} in relationship '{$method}': expected a string id.");
            }
            $ids[] = $value;
        }
        if (count(array_unique($ids)) > 1) {
            throw new InvalidRequestException("Duplicate referenced document in relationship '{$method}'.");
        }

        return $ids[0] ?? null;
    }

    /**
     * A key of the client's payload, safe to put in an exception message (logs, error pages): a plain field name
     * ([A-Za-z0-9_.-], up to 64 characters) between single quotes, as before; any other key as a JSON string of its
     * first 64 characters (control characters, quotes and non-ASCII characters escaped, so it cannot forge a log line),
     * followed by "..." when it is longer.
     */
    private static function quotedKey(string $key): string
    {
        if (preg_match('/\A[A-Za-z0-9_.\-]{1,64}\z/', $key) === 1) {
            return "'{$key}'";
        }
        $excerpt = mb_substr($key, 0, 64);

        return (string) json_encode($excerpt, JSON_INVALID_UTF8_SUBSTITUTE).($excerpt === $key ? '' : '...');
    }
}
