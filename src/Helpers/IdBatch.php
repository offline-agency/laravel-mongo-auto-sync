<?php

namespace OfflineAgency\MongoAutoSync\Helpers;

use Illuminate\Database\Eloquent\Builder;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\Exception as DriverException;
use MongoDB\Exception\Exception as LibraryException;
use MongoDB\Laravel\Connection as MongoConnection;
use MongoDB\Laravel\Eloquent\Builder as MongoEloquentBuilder;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use OfflineAgency\MongoAutoSync\Eloquent\Builder as PackageBuilder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;

/**
 * Batched `_id $in` reads and writes of referenced documents (mongo-sync:analyse, target sync).
 *
 * - fallbackReason(): whether one `_id $in` query for many ids returns what one query per id returns, from the
 *   compiled query of a model with its global scopes. A batch is used only for a plain find filter; any find
 *   option outside a neutral allow-list (limit, skip, sort, collation, let, projection...), an $expr / $where /
 *   $text / geo filter, an aggregation, after-query callbacks or a default collation of the collection (it applies
 *   to string ids when the query has no collation option) make the caller read id by id; so does a read path that
 *   may reshape the results of get() (readPathReason(): a custom Eloquent or query builder, or collection).
 * - chunks(): bounds the id list of one command by a count and an estimated BSON size, so neither the read nor the
 *   write that follows can grow past the 16 MB command limit, whatever the number of references of a source.
 *
 * Internal to the package, except flushCollations(), a supported entry point.
 */
final class IdBatch
{
    /**
     * Ids per chunk; a read sends both stored forms of an id, so its $in list holds at most twice as many values.
     *
     * @internal
     */
    public const CHUNK_IDS = 250;

    /**
     * Estimated BSON size of the id values of one chunk.
     *
     * @internal
     */
    public const CHUNK_BYTES = 524288;

    /** find options that do not change which documents are returned or what they contain. */
    private const NEUTRAL_OPTIONS = ['typeMap', 'maxTimeMS', 'session', 'readPreference', 'readConcern', 'hint', 'comment', 'batchSize', 'noCursorTimeout'];

    /** @var array<string, string|null> collationReason() by connection, database and collection */
    private static array $collations = [];

    /** Eloquent builders whose get() returns every document the query matches (the package's own and its parent). */
    private const KNOWN_BUILDERS = [PackageBuilder::class, MongoEloquentBuilder::class];

    /** Filter operators that the batched read does not reproduce reliably. */
    private const SHAPING_OPERATORS = ['$expr', '$where', '$text', '$near', '$nearSphere', '$geoNear', '$geoIntersects', '$geoWithin'];

    /**
     * Why a batch of `_id $in` reads would not be equivalent to one read per id, or null when it is.
     *
     * @param  Builder<MDModel>  $query  the query of the model (its global scopes are applied here)
     *
     * @internal
     */
    public static function fallbackReason(Builder $query): ?string
    {
        $reason = self::readPathReason($query);
        if ($reason !== null) {
            return $reason;
        }

        $scoped = $query->applyScopes();
        $base = $scoped->getQuery();
        if (self::afterQueryCallbacks($scoped) !== [] || self::afterQueryCallbacks($base) !== []) {
            return 'its query has after-query callbacks';
        }

        // an MDModel is always read through laravel-mongodb's query builder; anything else is not batched
        $mongo = $base instanceof MongoQueryBuilder ? $base : null;
        $command = $mongo !== null ? (clone $mongo)->toMql() : ['unknown' => []];
        $find = $command['find'] ?? null;
        if (count($command) !== 1 || ! is_array($find)) {
            return 'its query compiles to '.implode(', ', array_keys($command));
        }

        $options = $find[1] ?? [];
        $shaping = array_diff(array_keys(is_array($options) ? $options : []), self::NEUTRAL_OPTIONS);
        if ($shaping !== []) {
            return 'its query uses '.implode(', ', $shaping);
        }

        $operators = array_values(array_intersect(self::SHAPING_OPERATORS, self::keysOf($find[0] ?? [])));
        if ($operators !== []) {
            return 'its filter uses '.implode(', ', $operators);
        }

        // a query without a collation option compares string ids with the default collation of the collection
        return $mongo !== null && is_string($mongo->from) ? self::collationReason($mongo->connection, $mongo->from) : null;
    }

    /**
     * Why the read path of $query may not return every document its filter matches, or null when it does: a read
     * of many ids (a batch, a filter on the ids a payload names) is then not what one read per id, or the read of
     * the whole relation, returns. The Eloquent builder must be the package's own (or laravel-mongodb's), the query
     * builder laravel-mongodb's, and the model must keep the package's newCollection(): a subclass may override
     * get(), getModels(), runSelect() or the collection and reshape the results (keep the first, filter, page).
     *
     * @param  Builder<covariant MDModel>  $query
     *
     * @internal
     */
    public static function readPathReason(Builder $query): ?string
    {
        if (! in_array($query::class, self::KNOWN_BUILDERS, true)) {
            return 'its Eloquent builder '.$query::class.' is not one the package reads in batches';
        }
        $base = $query->getQuery();
        if ($base::class !== MongoQueryBuilder::class) {
            return 'its query builder '.$base::class.' is not one the package reads in batches';
        }
        $declaring = (new ReflectionMethod($query->getModel(), 'newCollection'))->getDeclaringClass()->getName();
        if ($declaring !== (new ReflectionMethod(MDModel::class, 'newCollection'))->getDeclaringClass()->getName()) {
            return 'its model overrides newCollection()';
        }

        return null;
    }

    /**
     * Forget the default collations of the target collections read so far in this process (supported public API).
     *
     * Batched target reads (target sync, mongo-sync:analyse) read the default collation of a target collection
     * once per process with listCollections and remember it, a refused or failed read included. Call this in a
     * long-running process (a queue worker, Octane) after a target collection was dropped and recreated with
     * another default collation, or after the listCollections privilege was granted, so the next batched read
     * looks the collation up again. It only clears a cache: it reads and writes nothing. mongo-sync:analyse calls
     * it at the start of each run.
     */
    public static function flushCollations(): void
    {
        self::$collations = [];
    }

    /**
     * Why the default collation of the collection (or view) prevents a batch; $collection is the logical name of
     * the query, the physical (prefixed) name is looked up and cached: it has one other than "simple", or
     * it cannot be read (listCollections needs the listCollections privilege; a refused or failed command leaves
     * the collation unknown, and the per-id read is correct whatever it is). Read once per connection, database
     * and collection (listCollections takes no session: it runs outside any transaction), a failure included, so
     * a write does not retry a refused command; a collection that does not exist yet has none and is not cached.
     */
    private static function collationReason(MongoConnection $connection, string $collection): ?string
    {
        // the physical name, as the query reads it: the connection's table prefix applied
        $collection = $connection->getCollection($collection)->getCollectionName();
        $key = $connection->getName().'|'.$connection->getDatabaseName().'|'.$collection;
        if (array_key_exists($key, self::$collations)) {
            return self::$collations[$key];
        }

        try {
            foreach ($connection->getDatabase()->listCollections(['filter' => ['name' => $collection]]) as $info) {
                $collation = (array) ($info->getOptions()['collation'] ?? []);

                return self::$collations[$key] = $collation !== [] && ($collation['locale'] ?? null) !== 'simple' ? 'its collection has a default collation' : null;
            }
        } catch (DriverException|LibraryException) {
            return self::$collations[$key] = 'the default collation of its collection cannot be read';
        }

        return null;
    }

    /**
     * $ids in chunks of at most CHUNK_IDS ids and CHUNK_BYTES of id values (both stored forms of each id counted).
     *
     * @template TId of int|string|ObjectId
     *
     * @param  list<TId>  $ids
     * @return list<list<TId>>
     *
     * @internal
     */
    public static function chunks(array $ids): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;
        foreach ($ids as $id) {
            $size = 0;
            foreach (SyncHelper::idVariants($id) as $variant) {
                // element type, array index key and value
                $size += 8 + (is_string($variant) ? strlen($variant) + 5 : 12);
            }
            if ($chunk !== [] && (count($chunk) >= self::CHUNK_IDS || $bytes + $size > self::CHUNK_BYTES)) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = $id;
            $bytes += $size;
        }
        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * @return array<mixed>
     */
    private static function afterQueryCallbacks(object $builder): array
    {
        $callbacks = (new ReflectionProperty($builder, 'afterQueryCallbacks'))->getValue($builder);

        return is_array($callbacks) ? $callbacks : [];
    }

    /**
     * Every key of a filter, at any depth.
     *
     * @return list<string>
     */
    private static function keysOf(mixed $filter): array
    {
        $filter = $filter instanceof stdClass ? (array) $filter : $filter;
        if (! is_array($filter)) {
            return [];
        }

        $keys = [];
        foreach ($filter as $key => $value) {
            $keys = [...$keys, (string) $key, ...self::keysOf($value)];
        }

        return $keys;
    }
}
