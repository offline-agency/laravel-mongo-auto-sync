<?php

namespace OfflineAgency\MongoAutoSync\Relationships;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use LogicException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\Collection;
use MongoDB\Laravel\Connection as MongoConnection;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use MongoDB\Laravel\Query\Grammar as MongoGrammar;
use MongoDB\UpdateResult;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Finds the target documents of a target sync and writes the mini model of a source on them (synchronous path,
 * SyncTargetJob, updateRelationWithSync() / removeRelationWithSync()).
 *
 * - A target is looked up through the target model's query, global scopes included (tenant, soft deletes,
 *   collation, $expr with let...). A ref id names the document stored with that id in either form (24-hex string
 *   or ObjectId); when both "twins" exist, the one stored with the type of the ref id is selected (a string ref id
 *   selects the string _id), whatever the sort of the scope.
 * - Every write filters by the exact stored _id of the selected targets (never both forms), together with the
 *   conditions of the global scopes and the filter options (collation, let) of the scoped query: a document outside
 *   the scope, or the twin of a target, is never written.
 * - A target that still exists but no longer matches the scope when its copy is written raises
 *   ConstrainedWriteMissedException (a deleted target is skipped, as a missing one).
 *
 * Scopes that only add conditions (the ordinary case) are read with one query per chunk of ids (IdBatch::chunks():
 * 250 ids or 512 KiB of id values) and written with one update per chunk. A scope that shapes its result (limit,
 * skip, sort, collation, let or other find options, $expr / $where / $text / geo filters, after-query callbacks:
 * IdBatch::fallbackReason()) is read id by id, as the lookup always did; under a collation that matches a string id
 * in another case, the document the collation matched is selected, and the write names it exactly
 * (SyncHelper::exactIdFilter(): an anchored case-sensitive pattern, which a collation does not apply to).
 *
 * A collection that laravel-mongodb sees as encrypted (Queryable Encryption: Connection::isAutoEncryptionEnabled())
 * is written as laravel-mongodb writes it: one updateOne per target, without update pipelines (an EmbedsMany copy
 * is replaced in place with an array filter, or pushed when the list does not hold it; not atomic against a
 * concurrent writer of the same source). Copies of the same source that are already duplicated in the list are each
 * replaced in place, not merged: only the pipeline path drops the duplicates.
 *
 * @internal
 */
final class TargetWriter
{
    /**
     * Query options that change which documents a filter matches: carried from the scoped query to the write.
     */
    private const FILTER_OPTIONS = ['session', 'maxTimeMS', 'collation', 'let'];

    /**
     * The targets $ids name, keyed by SyncHelper::idKey() of the id (ids without a document are absent).
     *
     * @param  iterable<mixed>  $ids
     * @return array<string, MDModel>
     *
     * @throws InvalidConfigurationException
     */
    public static function find(MDModel $targetModel, iterable $ids): array
    {
        $byKey = [];
        foreach ($ids as $id) {
            if ($id instanceof ObjectId || (is_string($id) && $id !== '') || is_int($id)) {
                $byKey[SyncHelper::idKey($id)] ??= $id;
            }
        }
        if ($byKey === []) {
            return [];
        }

        $scoped = self::scopedQuery($targetModel);
        // a scope that cannot filter the write is rejected before anything is read or written
        self::assertScopeCanFilter($targetModel);

        $found = [];
        if (IdBatch::fallbackReason(clone $scoped) !== null) {
            // the result of the scope depends on the filter (a window, a collation, a callback): one read per id, as
            // the lookup always did; the document it returns is the target, even when its _id is not a strict form
            // of the id (a collation that ignores the case)
            foreach ($byKey as $idKey => $id) {
                $selected = self::select(SyncHelper::whereIdIn(clone $scoped, [$id])->get()->all(), $id, lenient: true);
                if ($selected !== null) {
                    $found[$idKey] = $selected;
                }
            }

            return $found;
        }

        // the candidates by the identity of their stored _id (an ObjectId and its lowercase hex string together),
        // with their read order: each id then looks at its own candidates only
        $index = [];
        $position = 0;
        foreach (IdBatch::chunks(array_values($byKey)) as $chunk) {
            foreach (SyncHelper::whereIdIn(clone $scoped, $chunk)->get()->all() as $candidate) {
                $key = $candidate instanceof MDModel ? SyncHelper::exactKey($candidate) : null;
                if ($key !== null) {
                    $index[SyncHelper::idKey($key)][$position] = $candidate;
                }
                $position++;
            }
        }
        foreach ($byKey as $idKey => $id) {
            // a 24-hex string in upper case names the ObjectId of its lowercase digits too
            $own = $index[$idKey] ?? [];
            $lower = is_string($id) ? SyncHelper::idKey(strtolower($id)) : $idKey;
            $candidates = $lower === $idKey ? $own : $own + ($index[$lower] ?? []);
            ksort($candidates);
            $selected = self::select($candidates, $id);
            if ($selected !== null) {
                $found[$idKey] = $selected;
            }
        }

        return $found;
    }

    /**
     * Reject, before anything is written, a target model whose global scopes cannot filter a write (they make its
     * query an aggregation or a distinct).
     *
     * @throws InvalidConfigurationException
     */
    public static function assertScopeCanFilter(MDModel $targetModel): void
    {
        $base = self::scopedQuery($targetModel)->getQuery();
        if ($base instanceof MongoQueryBuilder) {
            SyncHelper::compiledFind($base);
        }
    }

    /**
     * Upsert $mini (the attributes of the source mini model) on the targets: an EmbedsMany target gets it in place of
     * the copies of the same source, in one atomic update (concurrent writers of other sources are kept, the
     * source is never duplicated); any other target gets it as its single value.
     *
     * With a $stamp (the state of the stored source the mini model was built from), the write is conditional: a
     * target that already holds the copy of a newer state of the same source, or a tombstone of its removal at a
     * newer state, is left as it is (see SyncStamp::allows()), and the target records the stamp (MDModel::SYNC_REFS).
     * Without a stamp the copy is written whatever the target holds (updateRelationWithSync(), as before 4.2).
     *
     * @param  array<array-key, MDModel>  $targets
     * @param  array<string, mixed>  $mini
     *
     * @throws ConstrainedWriteMissedException
     * @throws InvalidConfigurationException
     */
    public static function upsert(MDModel $targetModel, array $targets, string $method, array $mini, bool $isEM, ?SyncStamp $stamp = null): void
    {
        self::assertMongoConnection($targetModel);
        $keys = self::keys($targets);
        if ($keys === []) {
            return;
        }

        $matched = self::write($targetModel, $keys, [], function (Collection $collection, array $filter, array $options, MongoGrammar $grammar, bool $encrypted, array $exact) use ($targetModel, $method, $mini, $isEM, $stamp) {
            $touch = self::touch($targetModel);
            if ($stamp !== null && ! ($encrypted && $collection->getWriteConcern()->getW() === 0)) {
                return self::writeStamped($collection, $filter, $options, $exact, $grammar, $encrypted, $touch, $method, $mini['ref_id'] ?? null, $stamp, $isEM, $grammar->prepareFieldsForQuery($mini, false));
            }
            if (! $isEM) {
                $update = $grammar->prepareFieldsForQuery(['$set' => [$method => $mini] + $touch]);

                return self::matched($encrypted ? $collection->updateOne($filter, $update, $options) : $collection->updateMany($filter, $update, $options));
            }

            $copy = $grammar->prepareFieldsForQuery($mini, false);
            $refIds = SyncHelper::idVariants($mini['ref_id'] ?? null);
            if ($encrypted) {
                // no update pipeline, one document per update. The scope is checked by the first step only, on the
                // list as it is stored: a null list becomes an empty one, any other gets the copies of the source
                // replaced where they are (an array filter: the position the user gave the copy is kept). Its own
                // first step may take the target out of a scope that reads the list (whereNull('sources')), so once
                // the target matched, a copy the list does not hold is pushed by its exact _id (unless a concurrent
                // writer of the source added it); a target that matched nothing is left alone
                $emptied = self::matched($collection->updateOne(['$and' => [$filter, [$method => null]]], ['$set' => [$method => []]], $options));
                $exactRefIds = SyncHelper::exactValues($refIds);
                $replaced = self::matched($collection->getWriteConcern()->getW() !== 0
                    ? $collection->updateOne(['$and' => [$filter, [$method => ['$ne' => null]]]], ['$set' => [$method.'.$[copy]' => $copy]], $options + ['arrayFilters' => [['copy.ref_id' => ['$in' => $exactRefIds]]]])
                    // array filters need an acknowledged write (w=0 reports no match anyway): the positional operator
                    // replaces the first copy of the source
                    : $collection->updateOne(['$and' => [$filter, [$method => ['$elemMatch' => ['ref_id' => ['$in' => $exactRefIds]]]]]], ['$set' => [$method.'.$' => $copy]], $options));
                $matched = $emptied === null || $replaced === null ? null : min(1, $emptied + $replaced);
                if ($matched !== 0) {
                    // unacknowledged (w=0): the match is unknown, the push keeps the scope as its filter
                    $target = $matched === null ? $filter : $exact;
                    $collection->updateOne(['$and' => [$target, [$method.'.ref_id' => ['$nin' => SyncHelper::exactValues($refIds)]]]], ['$push' => [$method => $copy]] + ($touch === [] ? [] : ['$set' => $grammar->prepareFieldsForQuery($touch)]), $options);
                }

                return $matched;
            }

            $set = [$method => self::replaceInPlace('$'.$method, $refIds, $copy)];
            foreach ($touch as $column => $value) {
                $set[$column] = ['$literal' => $value];
            }

            return self::matched($collection->updateMany($filter, [['$set' => $set]], $options));
        });

        // an unacknowledged write (w=0) reports no count: a target that left its scope cannot be detected
        if ($matched !== null && $matched < count($keys)) {
            // a deleted target is skipped, as a target that is not found; one that moved out of the scope is reported
            $existing = 0;
            foreach (IdBatch::chunks($keys) as $chunk) {
                $existing += SyncHelper::whereExactKeys($targetModel->newQueryWithoutScopes(), $chunk)->count();
            }
            if ($existing > $matched) {
                throw new ConstrainedWriteMissedException(sprintf("A target of '%s' (%s) no longer matches its global scopes: its copy was not written.", $method, $targetModel::class));
            }
        }
    }

    /**
     * Remove the copies of the source $sourceId from the targets: from an EmbedsMany, or the EmbedsOne that still
     * holds it. Without a stamp, only the targets that still match the scope and hold a copy are written. With a
     * $stamp (state REMOVED, or DELETED when the source no longer exists) every target that matches the scope
     * records it, holding a copy or not (a tombstone: a stale upsert of an older state cannot add the copy back),
     * and the copy is removed only when the stamp is not older than the copy (SyncStamp::allows()).
     *
     * @param  array<array-key, MDModel>  $targets
     *
     * @throws InvalidConfigurationException
     */
    public static function remove(MDModel $targetModel, array $targets, string $method, mixed $sourceId, bool $isEO, bool $isEM, ?SyncStamp $stamp = null): void
    {
        self::assertMongoConnection($targetModel);
        $refIds = SyncHelper::idVariants($sourceId);
        $keys = self::keys($targets);
        if ($refIds === [] || $keys === [] || (! $isEM && ! $isEO)) {
            return;
        }

        if ($stamp !== null) {
            self::write($targetModel, $keys, [], function (Collection $collection, array $filter, array $options, MongoGrammar $grammar, bool $encrypted, array $exact) use ($targetModel, $method, $sourceId, $stamp, $isEM) {
                if ($encrypted && $collection->getWriteConcern()->getW() === 0) {
                    // unacknowledged: no conditional multi-step write on an encrypted collection, the copy is removed
                    // as without a stamp
                    return self::removeCopies($collection, ['$and' => [$filter, [$method.'.ref_id' => ['$in' => SyncHelper::exactValues(SyncHelper::idVariants($sourceId))]]]], $options, $grammar, true, $targetModel, $method, SyncHelper::exactValues(SyncHelper::idVariants($sourceId)), $isEM);
                }

                return self::writeStamped($collection, $filter, $options, $exact, $grammar, $encrypted, self::touch($targetModel), $method, $sourceId, $stamp, $isEM, null);
            });

            return;
        }

        // the copies by their exact ref_id: under a case-insensitive collation (the scope's, or the collection's
        // default) "alpha" would also match the copies of the source "ALPHA"
        $exactRefIds = SyncHelper::exactValues($refIds);
        self::write($targetModel, $keys, [$method.'.ref_id' => ['$in' => $exactRefIds]], fn (Collection $collection, array $filter, array $options, MongoGrammar $grammar, bool $encrypted) => self::removeCopies($collection, $filter, $options, $grammar, $encrypted, $targetModel, $method, $exactRefIds, $isEM));
    }

    /**
     * Remove the copies matched by $exactRefIds from the targets $filter matches (unconditional).
     *
     * @param  array<string, mixed>  $filter
     * @param  array<string, mixed>  $options
     * @param  list<mixed>  $exactRefIds
     */
    private static function removeCopies(Collection $collection, array $filter, array $options, MongoGrammar $grammar, bool $encrypted, MDModel $targetModel, string $method, array $exactRefIds, bool $isEM): ?int
    {
        $touch = self::touch($targetModel);
        $update = $grammar->prepareFieldsForQuery($isEM
            ? ['$pull' => [$method => ['ref_id' => ['$in' => $exactRefIds]]]] + ($touch === [] ? [] : ['$set' => $touch])
            : ['$set' => [$method => null] + $touch]);

        return self::matched($encrypted ? $collection->updateOne($filter, $update, $options) : $collection->updateMany($filter, $update, $options));
    }

    /**
     * Number of attempts of the conditional write of an encrypted target before it gives up (each attempt fails only
     * because another writer changed the entry of the same source in between).
     */
    private const STAMPED_ATTEMPTS = 10;

    /**
     * Test hook: called between the read and the claim of the conditional write of an encrypted target.
     *
     * @internal
     *
     * @var (callable(): void)|null
     */
    public static $beforeClaim = null;

    /**
     * The conditional write of the copy of a source ($copy, or null for a removal) with $stamp (see upsert() and
     * remove()). Returns the number of targets the scoped filter matched, written or not.
     *
     * Without Queryable Encryption: one pipeline update per chunk, atomic per document: the entry of the source
     * (MDModel::SYNC_REFS) decides, on the server, whether the copy, the entry and updated_at are written.
     *
     * Queryable Encryption (no update pipelines): per target, the entry is read with the scoped filter, the rule is
     * evaluated, then the entry is claimed by a compare-and-set on its stored value (retried when another writer of the
     * same source changed it in between), and the copy is written by steps that each require the entry to still be the
     * claimed one: a newer writer that claims the entry after us makes our remaining steps match nothing, and its own
     * steps overwrite what ours wrote. The copy and the entry are not written atomically together: between two steps a
     * reader can see the new entry with the old copy.
     *
     * @param  array<string, mixed>  $filter
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $exact
     * @param  array<string, mixed>  $touch
     * @param  array<string, mixed>|null  $copy
     *
     * @throws ConstrainedWriteMissedException
     */
    private static function writeStamped(Collection $collection, array $filter, array $options, array $exact, MongoGrammar $grammar, bool $encrypted, array $touch, string $method, mixed $sourceId, SyncStamp $stamp, bool $isEM, ?array $copy): ?int
    {
        $refIds = SyncHelper::idVariants($sourceId);
        $refId = SyncStamp::storedRefId($sourceId);
        $field = '$'.$method;
        $exactRefIds = SyncHelper::exactValues($refIds);
        $value = match (true) {
            $copy !== null && $isEM => self::replaceInPlace($field, $refIds, $copy),
            $copy !== null => ['$literal' => $copy],
            $isEM => ['$cond' => [['$isArray' => $field], ['$filter' => ['input' => $field, 'as' => 'copy', 'cond' => ['$not' => [self::isRefIdOf('$$copy.ref_id', $refIds)]]]], $field]],
            default => ['$cond' => [self::isRefIdOf($field.'.ref_id', $refIds), null, $field]],
        };

        if (! $encrypted) {
            $guarded = fn (mixed $then, string $else) => ['$let' => ['vars' => ['entry' => self::entryExpression($method, $refIds)], 'in' => ['$cond' => [self::allowedExpression($stamp), $then, $else]]]];
            $set = [
                $method => $guarded($value, $field),
                MDModel::SYNC_REFS => $guarded(['$concatArrays' => [
                    ['$filter' => ['input' => ['$ifNull' => ['$'.MDModel::SYNC_REFS, []]], 'as' => 'other', 'cond' => ['$not' => [self::isEntryOf('$$other', $method, $refIds)]]]],
                    [self::newEntryExpression($stamp, $method, $refId)],
                ]], '$'.MDModel::SYNC_REFS),
            ];
            foreach ($touch as $column => $now) {
                $set[$column] = $guarded(['$literal' => $now], '$'.$column);
            }

            return self::matched($collection->updateMany($filter, [['$set' => $set]], $options));
        }

        $read = ['projection' => [MDModel::SYNC_REFS => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']] + $options;
        for ($attempt = 1; ; $attempt++) {
            $stored = $collection->findOne($filter, $read);
            if (! is_array($stored)) {
                return 0;
            }
            $entry = SyncStamp::entryIn($stored[MDModel::SYNC_REFS] ?? null, $method, $refIds);
            if (! $stamp->allows($entry)) {
                return 1;
            }
            $claimed = $stamp->entryFor($entry, $method, $refId);
            if (self::$beforeClaim !== null) {
                (self::$beforeClaim)();
            }
            $claim = $entry === null
                ? $collection->updateOne(['$and' => [$exact, [MDModel::SYNC_REFS => ['$not' => ['$elemMatch' => ['m' => $method, 'id' => ['$in' => $exactRefIds]]]]]]], ['$push' => [MDModel::SYNC_REFS => $claimed]], $options)
                : $collection->updateOne(['$and' => [$exact, self::entryIs($method, $refIds, $entry)]], ['$set' => [MDModel::SYNC_REFS.'.$[entry]' => $claimed]], $options + ['arrayFilters' => [['entry.m' => $method, 'entry.id' => ['$in' => $exactRefIds]]]]);
            if ($claim->getMatchedCount() > 0) {
                break;
            }
            if ($attempt >= self::STAMPED_ATTEMPTS) {
                throw new ConstrainedWriteMissedException(sprintf("The copy of '%s' on a target of %s changed %d times while it was written: not written.", $method, $collection->getCollectionName(), $attempt));
            }
        }

        $own = ['$and' => [$exact, self::entryIs($method, $refIds, $claimed)]];
        $touched = $touch === [] ? [] : $grammar->prepareFieldsForQuery($touch);
        if ($copy !== null && $isEM) {
            $collection->updateOne(['$and' => [$own, [$method => null]]], ['$set' => [$method => []]], $options);
            $collection->updateOne(['$and' => [$own, [$method => ['$ne' => null]]]], ['$set' => [$method.'.$[copy]' => $copy] + $touched], $options + ['arrayFilters' => [['copy.ref_id' => ['$in' => $exactRefIds]]]]);
            $collection->updateOne(['$and' => [$own, [$method.'.ref_id' => ['$nin' => $exactRefIds]]]], ['$push' => [$method => $copy]], $options);
        } elseif ($copy !== null) {
            $collection->updateOne($own, ['$set' => [$method => $copy] + $touched], $options);
        } else {
            $holds = ['$and' => [$own, [$method.'.ref_id' => ['$in' => $exactRefIds]]]];
            $collection->updateOne($holds, $isEM ? ['$pull' => [$method => ['ref_id' => ['$in' => $exactRefIds]]]] + ($touched === [] ? [] : ['$set' => $touched]) : ['$set' => [$method => null] + $touched], $options);
        }

        return 1;
    }

    /**
     * The aggregation expression of the entry of the source $refIds in $method (missing when the target holds none).
     *
     * @param  list<int|string|ObjectId>  $refIds
     * @return array<string, mixed>
     */
    private static function entryExpression(string $method, array $refIds): array
    {
        return ['$arrayElemAt' => [['$filter' => [
            'input' => ['$ifNull' => ['$'.MDModel::SYNC_REFS, []]],
            'as' => 'entry',
            'cond' => self::isEntryOf('$$entry', $method, $refIds),
        ]], 0]];
    }

    /**
     * Whether the entry $variable is the one of the source $refIds in $method.
     *
     * @param  list<int|string|ObjectId>  $refIds
     * @return array<string, mixed>
     */
    private static function isEntryOf(string $variable, string $method, array $refIds): array
    {
        return ['$and' => [['$eq' => [$variable.'.m', ['$literal' => $method]]], self::isRefIdOf($variable.'.id', $refIds)]];
    }

    /**
     * A query condition: the stored entry of the source is exactly $entry.
     *
     * @param  list<int|string|ObjectId>  $refIds
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function entryIs(string $method, array $refIds, array $entry): array
    {
        return ['$expr' => ['$eq' => [self::entryExpression($method, $refIds), ['$literal' => $entry]]]];
    }

    /**
     * SyncStamp::allows() as an aggregation expression on the variable $$entry.
     *
     * @return array<string, mixed>|bool
     */
    private static function allowedExpression(SyncStamp $stamp): array|bool
    {
        if ($stamp->state === SyncStamp::DELETED) {
            return true;
        }
        $epoch = ['$literal' => $stamp->epoch];
        $revision = ['$literal' => $stamp->revision];

        return ['$or' => [
            ['$eq' => [['$type' => '$$entry'], 'missing']],
            ['$and' => [
                ['$not' => [['$in' => [$epoch, ['$ifNull' => ['$$entry.d', []]]]]]],
                ['$or' => [
                    ['$ne' => ['$$entry.e', $epoch]],
                    ['$and' => [['$eq' => ['$$entry.s', SyncStamp::REMOVED]], [$stamp->state === SyncStamp::PRESENT ? '$lt' : '$lte' => ['$$entry.r', $revision]]]],
                    ['$and' => [['$not' => [['$in' => ['$$entry.s', [SyncStamp::REMOVED, SyncStamp::DELETED]]]]], ['$lte' => ['$$entry.r', $revision]]]],
                ]],
            ]],
        ]];
    }

    /**
     * SyncStamp::entryFor() as an aggregation expression on the variable $$entry.
     *
     * @return array<string, mixed>
     */
    private static function newEntryExpression(SyncStamp $stamp, string $method, int|string $refId): array
    {
        $missing = ['$eq' => [['$type' => '$$entry'], 'missing']];
        $deleted = $stamp->state === SyncStamp::DELETED;
        $epoch = $deleted ? ['$cond' => [$missing, ['$literal' => $stamp->epoch], '$$entry.e']] : ['$literal' => $stamp->epoch];
        // the incarnations listed as deleted, with the one of the entry when it is deleted and another one writes
        $dead = ['$concatArrays' => [
            ['$ifNull' => ['$$entry.d', []]],
            ['$cond' => [['$and' => [['$eq' => ['$$entry.s', SyncStamp::DELETED]], ['$ne' => ['$$entry.e', $epoch]]]], ['$$entry.e'], []]],
        ]];

        return [
            'm' => ['$literal' => $method],
            'id' => ['$literal' => $refId],
            'r' => $deleted ? ['$cond' => [$missing, ['$literal' => $stamp->revision], '$$entry.r']] : ['$literal' => $stamp->revision],
            'e' => $epoch,
            's' => ['$literal' => $stamp->state],
            'd' => ['$let' => ['vars' => ['dead' => $dead], 'in' => ['$cond' => [['$gt' => [['$size' => '$$dead'], 0]], '$$dead', '$$REMOVE']]]],
        ];
    }

    /**
     * The query of the target model with its global scopes applied once (a whereHas scope reads its related
     * documents once), so the lookup and the write share the same conditions and options.
     *
     * @return EloquentBuilder<MDModel>
     */
    private static function scopedQuery(MDModel $targetModel): EloquentBuilder
    {
        self::assertMongoConnection($targetModel);

        return SyncHelper::scopedOnce($targetModel->newQuery());
    }

    private static function assertMongoConnection(MDModel $targetModel): void
    {
        $connection = $targetModel->getConnection();
        if (! $connection instanceof MongoConnection) {
            throw new LogicException('Target sync requires a MongoDB connection, got '.get_class($connection));
        }
    }

    /**
     * The candidate stored with the type of $id, otherwise one stored with its other form; with $lenient (the
     * candidates are the result of a read of $id alone), otherwise the first candidate the read returned.
     *
     * @param  array<array-key, mixed>  $candidates
     */
    private static function select(array $candidates, mixed $id, bool $lenient = false): ?MDModel
    {
        $other = null;
        $first = null;
        foreach ($candidates as $candidate) {
            $key = $candidate instanceof MDModel ? SyncHelper::exactKey($candidate) : null;
            $first ??= $key === null ? null : $candidate;
            if ($key === null || ! SyncHelper::isFormOf($key, $id)) {
                continue;
            }
            if (SyncHelper::isFormOf($key, $id, exact: true)) {
                return $candidate;
            }
            $other ??= $candidate;
        }

        return $other ?? ($lenient ? $first : null);
    }

    /**
     * @param  array<array-key, MDModel>  $targets
     * @return list<int|string|ObjectId>
     */
    private static function keys(array $targets): array
    {
        $keys = [];
        foreach ($targets as $target) {
            $key = SyncHelper::exactKey($target);
            if ($key !== null) {
                $keys[$key instanceof ObjectId ? 'oid:'.$key : SyncHelper::idKey($key)] = $key;
            }
        }

        return array_values($keys);
    }

    /**
     * Run $update on the documents stored with $keys that still match the global scopes of the target model, with
     * the filter options of the scoped query (session, maxTimeMS, collation, let): once per chunk of keys, or once
     * per key on a collection laravel-mongodb sees as encrypted. Returns the number of documents matched, or null
     * when a write was not acknowledged (write concern w=0: the server reports no count). $update gets the
     * collection, the scoped filter, the options, the grammar, whether the collection is encrypted, and the filter on
     * the exact keys alone (for a step that must not depend on the scope once the scoped step matched).
     *
     * @param  list<int|string|ObjectId>  $keys
     * @param  array<string, mixed>  $condition  an extra filter
     * @param  callable(Collection, array<string, mixed>, array<string, mixed>, MongoGrammar, bool, array<string, mixed>): ?int  $update
     *
     * @throws InvalidConfigurationException
     */
    private static function write(MDModel $targetModel, array $keys, array $condition, callable $update): ?int
    {
        $query = self::scopedQuery($targetModel)->getQuery();
        $base = $query instanceof MongoQueryBuilder ? $query : throw new LogicException('Target sync requires a MongoDB query builder.');
        $grammar = $base->getGrammar();
        $grammar = $grammar instanceof MongoGrammar ? $grammar : throw new LogicException('Target sync requires the MongoDB query grammar.');
        $connection = $targetModel->getConnection();
        // the decision laravel-mongodb's query builder makes for an update (Queryable Encryption forbids
        // multi-document updates)
        $encrypted = $connection instanceof MongoConnection && $connection->isAutoEncryptionEnabled(SyncHelper::toString($base->from));
        // the conditions of the scope, not its window: the documents to write are named by their keys
        $base->limit = null;
        $base->offset = null;
        $base->orders = null;

        $matched = 0;
        foreach ($encrypted ? array_map(fn ($key) => [$key], $keys) : IdBatch::chunks($keys) as $chunk) {
            $written = clone $base;
            $exact = SyncHelper::exactIdFilter($chunk);
            $written->wheres[] = ['type' => 'raw', 'sql' => $exact + $condition, 'boolean' => 'and'];
            [$filter, $options] = SyncHelper::compiledFind($written);
            $options = array_intersect_key($options, array_flip(self::FILTER_OPTIONS));
            $result = $written->raw(fn (Collection $collection) => $update($collection, $filter, $options, $grammar, $encrypted, $exact));
            $matched = $matched === null || $result === null ? null : $matched + (is_int($result) ? $result : throw new LogicException('Target write returned no matched count.'));
        }

        return $matched;
    }

    /**
     * The aggregation expression of an EmbedsMany list with the copy of a source written once: in place of the first
     * copy of that source (the position the user gave it is kept), without the copies of the same source that follow
     * it, or appended when the list holds none. O(n) on the list: a slice before the first copy, the copy, and the
     * rest without the source.
     *
     * @param  list<int|string|ObjectId>  $refIds
     * @param  array<string, mixed>  $copy
     * @return array<string, mixed>
     */
    private static function replaceInPlace(string $list, array $refIds, array $copy): array
    {
        $notMine = fn (string $variable) => ['$not' => [self::isRefIdOf('$$'.$variable.'.ref_id', $refIds)]];

        return ['$let' => [
            'vars' => ['list' => ['$ifNull' => [$list, []]]],
            'in' => ['$let' => [
                'vars' => [
                    'at' => ['$indexOfArray' => [['$map' => ['input' => '$$list', 'as' => 'copy', 'in' => self::isRefIdOf('$$copy.ref_id', $refIds)]], true]],
                    'size' => ['$size' => '$$list'],
                ],
                'in' => ['$cond' => [
                    ['$eq' => ['$$at', -1]],
                    ['$concatArrays' => ['$$list', [['$literal' => $copy]]]],
                    ['$concatArrays' => [
                        // $slice needs a positive count: the empty parts are written as []
                        ['$cond' => [['$gt' => ['$$at', 0]], ['$slice' => ['$$list', '$$at']], []]],
                        [['$literal' => $copy]],
                        ['$filter' => [
                            'input' => ['$cond' => [
                                ['$lt' => [['$add' => ['$$at', 1]], '$$size']],
                                ['$slice' => ['$$list', ['$add' => ['$$at', 1]], ['$subtract' => ['$$size', ['$add' => ['$$at', 1]]]]]],
                                [],
                            ]],
                            'as' => 'rest',
                            'cond' => $notMine('rest'),
                        ]],
                    ]],
                ]],
            ]],
        ]];
    }

    /**
     * An aggregation expression: whether $field is exactly one of $refIds. Aggregation comparisons ($eq, $in) use the
     * collation of the command, a regular expression does not: a string is compared by an anchored pattern (on a
     * string value only: $regexMatch rejects other types), other ids by $eq (a collation does not compare them).
     *
     * @param  list<int|string|ObjectId>  $refIds
     * @return array<string, mixed>
     */
    private static function isRefIdOf(string $field, array $refIds): array
    {
        $exact = [];
        foreach (SyncHelper::exactValues($refIds) as $refId) {
            $exact[] = $refId instanceof Regex
                ? ['$cond' => [['$eq' => [['$type' => $field], 'string']], ['$regexMatch' => ['input' => $field, 'regex' => $refId]], false]]
                : ['$eq' => [$field, ['$literal' => $refId]]];
        }

        return ['$or' => $exact];
    }

    /**
     * The number of documents an update matched, or null when it was not acknowledged (write concern w=0).
     */
    private static function matched(UpdateResult $result): ?int
    {
        return $result->isAcknowledged() ? $result->getMatchedCount() : null;
    }

    /**
     * The updated_at value to $set with an atomic target write (none without timestamps or updated_at column).
     *
     * @return array<string, mixed>
     */
    private static function touch(MDModel $targetModel): array
    {
        $column = $targetModel->getUpdatedAtColumn();
        if (! $targetModel->usesTimestamps() || $column === null) {
            return [];
        }

        return [$column => $targetModel->fromDateTime($targetModel->freshTimestamp())];
    }
}
