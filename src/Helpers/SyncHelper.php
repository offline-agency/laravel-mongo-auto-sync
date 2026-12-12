<?php

namespace OfflineAgency\MongoAutoSync\Helpers;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use JsonException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use ReflectionProperty;
use stdClass;
use Stringable;

class SyncHelper
{
    /**
     * @param  array<mixed>|null  $mlCollection
     * @return string
     */
    public static function getTranslatedContent($mlCollection)
    {
        if (! is_array($mlCollection)) {
            return '';
        }

        $value = $mlCollection[self::cl()] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @return string current Lang
     */
    public static function cl()
    {
        $locale = Config::get('app.locale');

        return is_string($locale) ? $locale : '';
    }

    /**
     * @param  array<mixed>|null  $destination
     * @param  mixed  $input  the value for the current locale
     * @return array<mixed> ready to be saved
     */
    public static function ml($destination, $input)
    {
        if (is_null($destination)) {
            $destination = [];
        }

        return array_merge($destination, [self::cl() => $input]);
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function isML($value)
    {
        if (! is_array($value)) {
            return false;
        }

        if (array_key_exists('is-ml', $value)) {
            return (bool) $value['is-ml'];
        } else {
            return false;
        }
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function isMD($value)
    {
        if (is_array($value) && array_key_exists('is-md', $value)) {
            return (bool) $value['is-md'];
        } else {
            return false;
        }
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function is_EM($value)
    {
        return $value === 'EmbedsMany';
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function is_EO($value)
    {
        return $value === 'EmbedsOne';
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function is_HM($value)
    {
        return $value === 'HasMany';
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function is_HO($value)
    {
        return $value === 'HasOne';
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function isEditable($value)
    {
        if (is_array($value) && array_key_exists('is-editable', $value)) {
            return (bool) $value['is-editable'];
        } else {
            return true;
        }
    }

    /**
     * @param  mixed  $value
     * @return bool
     */
    public static function hasTarget($value)
    {
        if (is_array($value) && array_key_exists('has-target', $value)) {
            return (bool) $value['has-target'];
        } else {
            return true;
        }
    }

    /**
     * Distinct ref_id values of an embedded relation value: null, a single mini model or array (EmbedsOne), or an
     * iterable of mini models or arrays (EmbedsMany). An ObjectId is returned as its hexadecimal string; an integer
     * stays an integer: 123 and "123" are two documents.
     *
     * @return list<int|string>
     */
    public static function refIds(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $items = self::isSingleEmbedded($value) ? [$value] : $value;
        if (! is_iterable($items)) {
            return [];
        }

        $ids = [];
        foreach ($items as $item) {
            $refId = match (true) {
                is_array($item) => $item['ref_id'] ?? null,
                $item instanceof Model => $item->getAttribute('ref_id'),
                is_object($item) => $item->ref_id ?? null,
                default => null,
            };
            if (is_string($refId) || $refId instanceof ObjectId) {
                $refId = (string) $refId;
            }
            if ($refId !== '' && (is_string($refId) || is_int($refId))) {
                $ids[] = $refId;
            }
        }

        return self::uniqueIds($ids);
    }

    /**
     * The key of a document as stored: an integer stays an integer (getKey() is cast to the model's key type,
     * a string), an ObjectId becomes its hexadecimal string.
     */
    public static function storedKey(Model $model): int|string
    {
        $key = $model->getAttributes()[$model->getKeyName()] ?? $model->getKey();

        return is_int($key) ? $key : self::toString($key);
    }

    /**
     * The key of a hydrated document exactly as stored: an ObjectId stays an ObjectId, a 24-hex string stays a
     * string, an integer stays an integer (null when the model holds no key). A write on that document filters by
     * this value only: an `_id $in` of both forms would also reach the document stored with the other form.
     */
    public static function exactKey(Model $model): int|string|ObjectId|null
    {
        $attributes = $model->getAttributes();
        $key = $attributes[$model->getKeyName()] ?? $attributes['id'] ?? $attributes['_id'] ?? null;

        return is_int($key) || is_string($key) || $key instanceof ObjectId ? $key : null;
    }

    /**
     * The filter and the options laravel-mongodb sends for $query (a find): an update or delete made through the
     * collection uses them, so it matches the documents the query reads. A query that laravel-mongodb runs as an
     * aggregation or a distinct (groups, aggregates) has no such filter.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     *
     * @throws InvalidConfigurationException
     */
    public static function compiledFind(MongoQueryBuilder $query): array
    {
        $find = $query->toMql()['find'] ?? null;
        if (! is_array($find) || ! is_array($find[0] ?? null) || ! is_array($find[1] ?? null)) {
            throw new InvalidConfigurationException(sprintf("The query of '%s' cannot filter a write: laravel-mongodb runs it as an aggregation or a distinct (check its global scopes).", SyncHelper::toString($query->from)));
        }

        return [self::attributes($find[0]), self::attributes($find[1])];
    }

    /**
     * Restrict $query to the documents whose _id is exactly one of $keys (stored values from exactKey(), no
     * variants), as whereIdIn() adds its filter.
     *
     * @template TBuilder of EloquentBuilder<*>
     *
     * @param  TBuilder  $query
     * @param  list<int|string|ObjectId>  $keys
     * @return TBuilder
     */
    public static function whereExactKeys(EloquentBuilder $query, array $keys): EloquentBuilder
    {
        $query->getQuery()->wheres[] = ['type' => 'raw', 'sql' => self::exactIdFilter($keys), 'boolean' => 'and'];

        return $query;
    }

    /**
     * $query with its global scopes applied once, into a clone (the caller's query is never changed), for reads and
     * writes that must all see the same conditions (a whereHas scope reads its related documents once). The result
     * reads as Eloquent's own get() reads $query: get() runs the after-query callbacks of the builder it is called
     * on, not those a global scope registers on the scoped clone, so only the caller's callbacks are kept (callbacks
     * a scope adds to the underlying query builder run, as they do in get()).
     *
     * @template TBuilder of EloquentBuilder<*>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function scopedOnce(EloquentBuilder $query): EloquentBuilder
    {
        $scoped = (clone $query)->applyScopes()->withoutGlobalScopes();
        $callbacks = new ReflectionProperty(EloquentBuilder::class, 'afterQueryCallbacks');
        $callbacks->setValue($scoped, $callbacks->getValue($query));

        return $scoped;
    }

    /**
     * A filter on the documents stored with exactly one of $keys, whatever collation the command carries: a
     * collation compares strings by its own rules (a case-insensitive one matches "alpha" with "ALPHA"), a regular
     * expression does not, so string keys are also matched by an anchored pattern of themselves. Without strings,
     * or without a collation, the plain `$in` decides (and uses the _id index).
     *
     * @param  list<int|string|ObjectId>  $keys
     * @return array<string, mixed>
     */
    public static function exactIdFilter(array $keys): array
    {
        $in = ['_id' => ['$in' => $keys]];
        $strings = array_values(array_filter($keys, is_string(...)));
        if ($strings === []) {
            return $in;
        }

        return ['$and' => [$in, ['_id' => ['$in' => self::exactValues($keys)]]]];
    }

    /**
     * $values for an `$in` / `$nin` / `$pull` condition that compares them exactly, whatever collation the command
     * runs with (the query's, or the collection's default): a string becomes an anchored case-sensitive pattern of
     * itself (a regular expression ignores the collation); other values (ObjectId, integers) are not compared by a
     * collation and stay as they are.
     *
     * @param  list<mixed>  $values
     * @return list<mixed>
     */
    public static function exactValues(array $values): array
    {
        return array_map(fn ($value) => is_string($value) ? new Regex('\A'.preg_quote($value).'\z') : $value, $values);
    }

    /**
     * Whether $key, a stored _id, is a form of $id: the same integer, the same string, or the ObjectId of a
     * 24-hex string (case-insensitive). With $exact, only the same BSON type: an ObjectId $id is matched by an
     * ObjectId key, any other $id by a key of its own type.
     */
    public static function isFormOf(int|string|ObjectId $key, mixed $id, bool $exact = false): bool
    {
        if ($id instanceof ObjectId) {
            return $key instanceof ObjectId ? (string) $key === (string) $id : (! $exact && $key === (string) $id);
        }
        if ($key instanceof ObjectId) {
            return ! $exact && is_string($id) && strtolower($id) === (string) $key;
        }

        return $key === $id;
    }

    /**
     * The identity of an id by BSON type and value, for comparisons: the integer 123 and the string "123" differ,
     * an ObjectId and its hexadecimal string do not.
     */
    public static function idKey(int|string|ObjectId $id): string
    {
        return is_int($id) ? 'int:'.$id : 'string:'.$id;
    }

    /**
     * Distinct ids, first occurrence kept, compared with idKey().
     *
     * @param  iterable<int|string>  $ids
     * @return list<int|string>
     */
    public static function uniqueIds(iterable $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            $unique[self::idKey($id)] ??= $id;
        }

        return array_values($unique);
    }

    /**
     * The ids of $ids that are not in $other, compared with idKey() (array_diff() compares string forms).
     *
     * @param  list<int|string>  $ids
     * @param  list<int|string>  $other
     * @return list<int|string>
     */
    public static function diffIds(array $ids, array $other): array
    {
        $exclude = array_flip(array_map(self::idKey(...), $other));

        return array_values(array_filter($ids, fn (int|string $id) => ! isset($exclude[self::idKey($id)])));
    }

    /**
     * The ids of $ids that are also in $other, compared with idKey().
     *
     * @param  list<int|string>  $ids
     * @param  list<int|string>  $other
     * @return list<int|string>
     */
    public static function intersectIds(array $ids, array $other): array
    {
        $keep = array_flip(array_map(self::idKey(...), $other));

        return array_values(array_filter($ids, fn (int|string $id) => isset($keep[self::idKey($id)])));
    }

    /**
     * A (string) cast that does not fail on arrays and objects: scalars, null and Stringable values (ObjectId)
     * are cast as usual, any other value is replaced by its type name.
     */
    public static function toString(mixed $value): string
    {
        return is_scalar($value) || $value === null || $value instanceof Stringable ? (string) $value : get_debug_type($value);
    }

    /**
     * The attributes of a stored document keyed by name, as Eloquent expects them; PHP turns numeric names into
     * integer keys, which Eloquent reads by their string value.
     *
     * @param  array<mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function attributes(array $attributes): array
    {
        $named = [];
        foreach ($attributes as $key => $value) {
            $named[(string) $key] = $value;
        }

        return $named;
    }

    /**
     * Whether destroyWithSync() deletes the children of a referenced (HasOne / HasMany) relationship: its
     * 'onParentDelete' policy ('delete' or 'retain'); without one, the 4.0 pre-release behaviour (children are
     * deleted only when the relationship declares a target).
     *
     * @param  array<mixed>  $relation
     *
     * @throws InvalidConfigurationException
     */
    public static function deletesReferencedChildren(array $relation): bool
    {
        $policy = $relation['onParentDelete'] ?? null;

        return match ($policy) {
            null => self::hasTarget($relation),
            'delete' => true,
            'retain' => false,
            default => throw new InvalidConfigurationException(sprintf("Invalid onParentDelete policy %s: expected 'delete' or 'retain'.", json_encode($policy))),
        };
    }

    /**
     * Compare two ids regardless of their representation (MongoDB\BSON\ObjectId or string).
     */
    public static function sameId(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        if (! (is_scalar($a) || $a instanceof Stringable) || ! (is_scalar($b) || $b instanceof Stringable)) {
            return false;
        }

        return (string) $a === (string) $b;
    }

    /**
     * A relationship payload must be a JSON string; the documents it references may only be identified by a
     * plain id: a string or null, and for ref_id also an integer (an integer _id of the target). Operators,
     * composite keys, lists and other numbers are rejected before they reach a query or the database. The documents of a JSON list or object (both are iterated by the parser) are
     * checked; an empty string and "null" hold no document, and a string that is not JSON is rejected (see
     * decodePayload()).
     *
     * @param  list<string>  $idKeys  ref_id for embedded relationships, id and _id for referenced ones
     *
     * @phpstan-assert string|null $value
     *
     * @throws InvalidRequestException
     */
    public static function assertSafeRefIds(string $key, mixed $value, array $idKeys = ['ref_id']): void
    {
        if ($value === null) {
            return;
        }
        if (! is_string($value)) {
            throw new InvalidRequestException(sprintf(
                "Invalid payload for relationship '%s': expected a JSON string, got %s.",
                $key,
                get_debug_type($value),
            ));
        }

        $objs = self::decodePayload($key, $value);
        if ($objs instanceof stdClass) {
            $objs = get_object_vars($objs);
        }
        if (! is_array($objs)) {
            return;
        }

        foreach ($objs as $obj) {
            if (! $obj instanceof stdClass) {
                continue;
            }
            foreach ($idKeys as $idKey) {
                $id = property_exists($obj, $idKey) ? $obj->{$idKey} : null;
                if ($id !== null && ! is_string($id) && ! ($idKey === 'ref_id' && is_int($id))) {
                    throw new InvalidRequestException(sprintf(
                        "Invalid %s in relationship '%s': expected a string id, got %s.",
                        $idKey,
                        $key,
                        get_debug_type($id),
                    ));
                }
            }
        }
    }

    /**
     * The documents of a relationship payload, iterated as the parser always did: the items of a JSON list or
     * the property values of a JSON object. An empty string and "null" hold no document; a string that is not
     * JSON, any other JSON value, or an item that is neither a JSON object nor null (an empty EmbedsOne), is
     * rejected instead of being read as an empty relationship.
     *
     * @return list<object|null>
     *
     * @throws InvalidRequestException
     */
    public static function payloadDocuments(string $key, string $value): array
    {
        $decoded = self::decodePayload($key, $value);
        $items = $decoded instanceof stdClass ? get_object_vars($decoded) : ($decoded ?? []);
        if (! is_array($items)) {
            throw new InvalidRequestException(sprintf("Invalid payload for relationship '%s': expected a JSON list or object, got %s.", $key, get_debug_type($decoded)));
        }

        $documents = [];
        foreach ($items as $item) {
            if (! is_object($item) && $item !== null) {
                throw new InvalidRequestException(sprintf("Invalid payload for relationship '%s': expected a JSON object or null for each document, got %s.", $key, get_debug_type($item)));
            }
            $documents[] = $item;
        }

        return $documents;
    }

    /**
     * Decode a relationship payload. An empty (or blank) string holds no document, like "null" and "[]"; any
     * other string must be valid JSON: a malformed payload used to decode to null and was read as an empty
     * relationship, which deleted every referenced child and cleared embedded lists.
     *
     * @throws InvalidRequestException
     */
    public static function decodePayload(string $key, string $value): mixed
    {
        if (trim($value) === '') {
            return null;
        }

        try {
            return json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidRequestException(sprintf("Invalid JSON in relationship '%s': %s.", $key, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Id keys checked by assertSafeRefIds() for a relationship type.
     *
     * @return list<string>
     */
    public static function idKeysFor(mixed $type): array
    {
        return self::is_HM($type) || self::is_HO($type) ? ['id', '_id'] : ['ref_id'];
    }

    /**
     * Restrict $query to the documents whose _id is one of $ids, in either stored form (idVariantsOf()). The filter
     * is added as laravel-mongodb's whereRaw() adds one (Illuminate's signature of whereRaw() takes an SQL string).
     *
     * @template TBuilder of EloquentBuilder<*>
     *
     * @param  TBuilder  $query
     * @param  iterable<mixed>  $ids
     * @return TBuilder
     */
    public static function whereIdIn(EloquentBuilder $query, iterable $ids): EloquentBuilder
    {
        $query->getQuery()->wheres[] = ['type' => 'raw', 'sql' => ['_id' => ['$in' => self::idVariantsOf($ids)]], 'boolean' => 'and'];

        return $query;
    }

    /**
     * idVariants() of every id, for an `_id $in` filter: whereIn('id', ...) casts a hexadecimal string to an
     * ObjectId and misses a document whose _id is stored as that string.
     *
     * @param  iterable<mixed>  $ids
     * @return list<int|string|ObjectId>
     */
    public static function idVariantsOf(iterable $ids): array
    {
        $variants = [];
        foreach ($ids as $id) {
            array_push($variants, ...self::idVariants($id));
        }

        return $variants;
    }

    /**
     * Both stored forms of an id (string and ObjectId), to match documents written by either. An integer has one
     * form: it matches the integer only, never the string of its digits.
     *
     * @return list<int|string|ObjectId>
     */
    public static function idVariants(mixed $id): array
    {
        if ($id instanceof ObjectId) {
            return [$id, (string) $id];
        }
        if (is_int($id)) {
            return [$id];
        }
        if (! is_string($id) || $id === '') {
            return [];
        }

        return strlen($id) === 24 && ctype_xdigit($id) ? [$id, new ObjectId($id)] : [$id];
    }

    private static function isSingleEmbedded(mixed $value): bool
    {
        if ($value instanceof Model) {
            return true;
        }
        if (is_array($value)) {
            return array_key_exists('ref_id', $value);
        }

        return $value instanceof stdClass;
    }

    /**
     * @param  mixed  $value
     * @param  string  $event
     * @return bool
     */
    public static function isFillable($value, $event)
    {
        if ($event === 'add') {
            return true;
        } else {
            return self::isEditable($value);
        }
    }

    /**
     * @param  string|mixed  $ref_id
     * @param  string  $modelOnTarget
     * @param  string  $methodOnTarget
     * @return Request
     */
    public static function getRequestToBeSync($ref_id, $modelOnTarget, Request $request, $methodOnTarget)
    {
        $new_req_embeded = new stdClass;
        /** @var MDModel $model */
        $model = new $modelOnTarget;
        /** @var array<string, mixed> $items */
        $items = $model->getItems();

        foreach ($items as $key => $item) {
            if ($key == 'ref_id') {
                $new_req_embeded->$key = $ref_id;
            } else {
                $new_req_embeded->$key = $request->input($key);
            }
        }

        $new_req = [];
        $new_req[$methodOnTarget] = json_encode($new_req_embeded);
        $request = new Request;
        $request->merge($new_req);

        return $request;
    }

    /**
     * @return bool
     */
    public static function isRequestReadyToBeProcessed(Request $request)
    {
        $requests = $request->all();
        unset($requests['_token']);

        foreach ($requests as $key => $val) {
            $pos = strpos($key, '-');
            if ($pos === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return Request
     */
    public static function removeSubCollectionInput(Request $request)
    {
        return $request;
    }

    /**
     * @param  array<mixed>  $additionalData
     * @return Request
     */
    public static function prepareRequest(Request $request, array $additionalData)
    {
        return $request->merge($additionalData);
    }

    /**
     * @param  string  $model
     * @param  bool  $is_EO
     * @param  bool  $is_EM
     * @return list<stdClass>
     */
    public static function getArrayWithEmptyObj($model, $is_EO, $is_EM)
    {
        $arr = [];
        if ($is_EO) {
            $obj = new stdClass;
            /** @var MDModel $embedObj */
            $embedObj = new $model;
            /** @var array<string, mixed> $EOitems */
            $EOitems = $embedObj->getItems();

            // Current Obj Create
            foreach ($EOitems as $EOkey => $item) {
                $obj->$EOkey = null;
            }

            $arr[] = $obj;
        }// $is_EM == empty array

        return $arr;
    }

    /**
     * @param  string  $method
     * @param  bool  $is_EO
     * @param  bool  $is_EM
     * @param  int|string  $i
     * @return string
     */
    public static function getCounterForRelationships($method, $is_EO, $is_EM, $i)
    {
        // Same rule as 3.x: no counter on the root level and for EmbedsOne, "-<i>" for nested EmbedsMany items
        if ($method === '' || $is_EO) {
            return '';
        }

        return '-'.$i;
    }
}
