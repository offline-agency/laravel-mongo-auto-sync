<?php

namespace OfflineAgency\MongoAutoSync\Helpers;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use MongoDB\BSON\Document;
use MongoDB\BSON\Regex;
use MongoDB\Collection as MongoDBCollection;
use MongoDB\Laravel\Query\Builder as QueryBuilder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use ReflectionProperty;

/**
 * Picks random models among the results of an Eloquent query without reading them all: a $sample aggregation
 * picks the ids, then one query reads those documents, so the models are hydrated, projected and eager loaded
 * exactly as the query's own get() would do it.
 *
 * Both reads run the query as it is (global scopes, soft deletes, filter, projection, sort, skip, limit, collation
 * and the other options, connection, transaction session): the sample is taken among the documents the query
 * returns (the page, when the query skips or limits) and the models come back in the order of the query.
 *
 * A query the aggregation cannot run the same way (grouping, distinct, a $natural sort, an option the aggregate
 * command does not accept, a skip or limit option that is not an integer, a $where/$near/$nearSphere filter, an
 * after query callback of the query itself, an Eloquent or query builder class of its own, a model that overrides
 * newCollection()) is sampled by reading its results instead.
 *
 * @internal Used by MDModel::getRandom() and getRandomRow().
 */
final class RandomSampler
{
    /**
     * The query options the aggregate command accepts (sort, skip, limit and projection become stages).
     */
    private const AGGREGATE_OPTIONS = [
        'allowDiskUse', 'batchSize', 'bypassDocumentValidation', 'collation', 'comment', 'hint', 'let', 'limit',
        'maxTimeMS', 'projection', 'readConcern', 'readPreference', 'session', 'skip', 'sort', 'typeMap',
        'writeConcern',
    ];

    /**
     * Query operators that a $match stage rejects.
     */
    private const FIND_ONLY_OPERATORS = ['$where', '$near', '$nearSphere'];

    private const ARRAY_TYPE_MAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    /**
     * Up to $size distinct random models among the results of $query, in the order of the query. Fewer models
     * come back only when the query returns fewer documents: then they are all of them.
     *
     * @template TModel of MDModel
     *
     * @param  EloquentBuilder<TModel>  $query
     * @param  array<int, mixed>  $exclude  ids, with their stored BSON type, of documents that must not be picked
     * @return Collection<int, TModel>
     */
    public static function sample(EloquentBuilder $query, int $size, array $exclude = []): Collection
    {
        // applyScopes() returns the builder itself when there is no scope: never change the caller's query. The
        // scopes are applied once, here: every read below runs on $scoped without its global scopes
        $scoped = (clone $query)->applyScopes()->withoutGlobalScopes();
        $base = $scoped->getQuery();
        // the before query callbacks shape the compiled query: apply them once, here, so that every read (the
        // sample, the read of the picked documents or the full read of the fallback) sees them and none runs them
        // again (a stateful callback, or one that pages, would select something else)
        $base->applyBeforeQueryCallbacks();
        // get() runs the after query callbacks of the builder it is called on, not those its global scopes register
        // (they are added to the scoped clone): the reads below run exactly the caller's ones
        $afterQueryCallbacks = new ReflectionProperty(EloquentBuilder::class, 'afterQueryCallbacks');
        $callerCallbacks = $afterQueryCallbacks->getValue($query);
        $afterQueryCallbacks->setValue($scoped, $callerCallbacks);
        // the after query callbacks run on the results of get() and may drop or replace models: only the full
        // result is the one they see, so such a query is read in full
        // a builder or query builder class of its own, or a model collection that keeps or drops models
        // (newCollection()), may reshape the results of get(): sampling the ids first would apply that only to the
        // picked models, so the query is read in full (the same rule as the batched reads, IdBatch::readPathReason())
        if (! $base instanceof QueryBuilder || ! self::supports($base) || $callerCallbacks !== []
            || IdBatch::readPathReason($query) !== null) {
            return self::fallback($scoped, $size, $exclude);
        }

        $ids = self::sampleIds($base, $size, $exclude);
        if ($ids === null) {
            return self::fallback($scoped, $size, $exclude);
        }
        if ($ids === []) {
            return $scoped->getModel()->newCollection();
        }

        // read the picked documents through the query itself (filter, projection, sort, options, eager loads):
        // the ids are in its page, so the paging is dropped and the ids are matched with their BSON type
        // (the scopes are already applied to $base, the query of $scoped)
        $base->limit = null;
        $base->offset = null;
        unset($base->options['skip'], $base->options['limit']);
        if (! $base->orders && ! isset($base->options['sort'])) {
            // the old path returned the picked models in the natural order, which is the _id order of most collections
            $base->orders = ['_id' => 1];
        }
        $base->wheres[] = ['type' => 'raw', 'sql' => ['_id' => ['$in' => self::exactIds($ids)]], 'boolean' => 'and'];

        return $scoped->get();
    }

    private static function supports(QueryBuilder $base): bool
    {
        $sort = $base->options['sort'] ?? $base->orders ?? [];

        return ! $base->groups && ! $base->aggregate && ! $base->distinct
            && ! array_key_exists('$natural', (array) $sort)
            && array_diff(array_keys($base->options), self::AGGREGATE_OPTIONS) === [];
    }

    /**
     * The ids, with their stored BSON type, of up to $size random documents of the query, or null when its
     * filter cannot run in an aggregation.
     *
     * @param  array<int, mixed>  $exclude
     * @return array<int, mixed>|null
     */
    private static function sampleIds(QueryBuilder $base, int $size, array $exclude): ?array
    {
        $excluded = [];
        foreach ($exclude as $id) {
            $excluded[self::key($id)] = $id;
        }

        // compile the query as the find command it runs (the same in every supported laravel-mongodb version)
        // and replay it as an aggregation: filter, then sort, skip and limit (so the sample stays in the page
        // of the query), then the sample, then only the ids
        $probe = clone $base;
        $probe->columns = ['_id'];
        $probe->projections = [];
        unset($probe->options['projection']);
        $find = $probe->toMql()['find'] ?? null;
        $filter = is_array($find) ? $find[0] ?? null : null;
        $options = is_array($find) ? $find[1] ?? null : null;
        if (! is_array($filter) || ! is_array($options) || self::usesFindOnlyOperator($filter)
            || array_diff(array_keys($options), self::AGGREGATE_OPTIONS) !== []
            // a skip or limit that is not an integer: the find command decides (and rejects it), not the sample
            || ! is_int($options['skip'] ?? 0) || ! is_int($options['limit'] ?? 0)) {
            return null;
        }

        $paging = $filter === [] ? [] : [['$match' => $filter]];
        if (isset($options['sort']) && $options['sort'] !== []) {
            $paging[] = ['$sort' => $options['sort']];
        }
        if (is_int($options['skip'] ?? null) && $options['skip'] > 0) {
            $paging[] = ['$skip' => $options['skip']];
        }
        if (is_int($options['limit'] ?? null) && $options['limit'] !== 0) {
            // a negative find limit returns abs(limit) documents in a single batch
            $paging[] = ['$limit' => abs($options['limit'])];
        }
        unset($options['sort'], $options['skip'], $options['limit'], $options['projection']);
        $options['typeMap'] = self::ARRAY_TYPE_MAP;

        $picked = [];
        do {
            $wanted = $size - count($picked);
            $pipeline = $paging;
            if ($excluded !== [] || $picked !== []) {
                // after the paging, so that the page stays the one of the query
                $pipeline[] = ['$match' => ['_id' => ['$nin' => self::exactIds(array_values($excluded + $picked))]]];
            }
            $pipeline[] = ['$sample' => ['size' => $wanted]];
            // only the ids are read, projected after $sample: a first stage $sample (no filter, page or exclusion)
            // picks a small sample from a random cursor instead of scanning the collection
            $pipeline[] = ['$project' => ['_id' => 1]];

            $documents = $probe->raw(fn (MongoDBCollection $collection) => $collection->aggregate($pipeline, $options));
            $found = 0;
            foreach ($documents as $document) {
                $found++;
                $id = is_array($document) ? $document['_id'] ?? null : null;
                $picked[self::key($id)] = $id;
            }
            // $sample may return a document twice when it is the first stage: sample again without the picked ones
        } while ($found === $wanted && count($picked) < $size);

        return array_values($picked);
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function usesFindOnlyOperator(array $value): bool
    {
        foreach ($value as $key => $item) {
            if (in_array($key, self::FIND_ONLY_OPERATORS, true) || (is_array($item) && self::usesFindOnlyOperator($item))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scoped query read in full, as the 3.x getRandom() did, for the queries the aggregation cannot sample.
     * $scoped already carries its global scopes and before query callbacks: get() does not apply them again.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $scoped
     * @param  array<int, mixed>  $exclude
     * @return Collection<int, TModel>
     */
    private static function fallback(EloquentBuilder $scoped, int $size, array $exclude): Collection
    {
        $excluded = [];
        foreach ($exclude as $id) {
            $excluded[self::key($id)] = true;
        }

        $models = $scoped->get();
        foreach ($models as $index => $model) {
            if (isset($excluded[self::key(self::storedId($model))])) {
                $models->forget($index);
            }
        }
        $models = $models->values();

        return $models->count() <= $size ? $models : $models->random($size);
    }

    private static function storedId(Model $model): mixed
    {
        $attributes = $model->getAttributes();

        return $attributes['id'] ?? $attributes['_id'] ?? null;
    }

    /**
     * The values of an `_id` $in / $nin that name exactly $ids: a collation (of the query or the collection's default
     * one) compares strings, so 'alpha' would also match 'ALPHA'. A string id becomes an anchored case-sensitive
     * pattern, which no collation applies to (and which still uses the _id index); other ids keep their BSON value.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, mixed>
     */
    private static function exactIds(array $ids): array
    {
        return array_map(fn ($id) => is_string($id) ? new Regex('\\A'.preg_quote($id).'\\z') : $id, $ids);
    }

    /**
     * A key that tells ids of different BSON types apart (an ObjectId and its hex string, 7 and '7').
     */
    private static function key(mixed $id): string
    {
        return Document::fromPHP(['id' => $id])->toCanonicalExtendedJSON();
    }
}
