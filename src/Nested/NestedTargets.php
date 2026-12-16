<?php

namespace OfflineAgency\MongoAutoSync\Nested;

use LogicException;
use MongoDB\BSON\ObjectId;
use MongoDB\Collection;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use MongoDB\Laravel\Query\Grammar as MongoGrammar;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\NestedTargetBudgetExceededException;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Declared nested targets (experimental, opt-in): copies of a source kept inside the embedded documents of a target,
 * besides the copy at methodOnTarget.
 *
 *     'categories' => [
 *         'type' => 'EmbedsMany', 'model' => MiniCategory::class,
 *         'modelTarget' => Category::class, 'methodOnTarget' => 'articles', 'modelOnTarget' => MiniArticle::class,
 *         'nestedTargets' => ['sections.articles', 'meta.pick'],
 *     ],
 *
 * A path is validated before anything is written: dot-separated segments of letters, digits and underscores (no
 * `$`, no operator, no positional or numeric segment), at most nested_targets.max_depth segments (default 3), each
 * segment an EmbedsOne / EmbedsMany relationship declared in the $mongoRelation of the model reached so far (starting
 * from modelTarget), the last one embedding modelOnTarget. The walk is identified by (class, relationship, related
 * class): a path that reaches the same identity twice (a model that embeds itself) is rejected as a cycle.
 *
 * The package never decides where a nested copy goes: it refreshes the copies of the source that are already
 * stored at the path (in place, every duplicate, order and sibling fields kept), and removes them when the source
 * stops referencing the target or is deleted. Lists that are null or missing, and elements that hold no copy, are
 * not written. The targets are the ones the source references, selected and filtered as the copy at methodOnTarget
 * is (global scopes of the target model, exact _id). A write that would reach more than nested_targets.max_targets
 * target documents throws NestedTargetBudgetExceededException before any nested copy is written.
 *
 * @internal
 */
final class NestedTargets
{
    private const SEGMENT = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    /**
     * Query options that change which documents a filter matches: carried from the scoped query to the write.
     */
    private const FILTER_OPTIONS = ['session', 'maxTimeMS', 'collation', 'let'];

    /**
     * The validated nested target paths of a relationship (none when it declares no nestedTargets).
     *
     * @param  array<string, mixed>  $relation
     * @return list<NestedTargetPath>
     *
     * @throws InvalidConfigurationException
     */
    public static function paths(string $sourceClass, string $method, array $relation): array
    {
        if (! array_key_exists('nestedTargets', $relation)) {
            return [];
        }
        $where = "Relationship '{$method}' of {$sourceClass}";
        if (config('laravel-mongo-auto-sync.nested_targets.enabled') !== true) {
            throw new InvalidConfigurationException("{$where} declares nestedTargets: they are experimental, enable laravel-mongo-auto-sync.nested_targets.enabled to use them.");
        }
        $declared = $relation['nestedTargets'];
        if (! is_array($declared) || $declared === [] || ! array_is_list($declared)) {
            throw new InvalidConfigurationException("{$where}: nestedTargets must be a non-empty list of paths.");
        }
        $modelTarget = $relation['modelTarget'] ?? null;
        $modelOnTarget = $relation['modelOnTarget'] ?? null;
        if (! is_string($modelTarget) || ! is_string($modelOnTarget)) {
            throw new InvalidConfigurationException("{$where}: nestedTargets need modelTarget and modelOnTarget.");
        }
        $maxDepth = self::limit('max_depth', 3);

        $paths = [];
        foreach ($declared as $path) {
            if (! is_string($path) || isset($paths[$path])) {
                throw new InvalidConfigurationException(sprintf('%s: invalid or repeated nested target path %s.', $where, json_encode($path)));
            }
            if ($path === ($relation['methodOnTarget'] ?? null)) {
                throw new InvalidConfigurationException("{$where}: nested target path '{$path}' is methodOnTarget, which is already synced.");
            }
            $names = explode('.', $path);
            foreach ($names as $name) {
                if (preg_match(self::SEGMENT, $name) !== 1) {
                    throw new InvalidConfigurationException(sprintf("%s: nested target path '%s' has an invalid segment %s (letters, digits and underscores only: no \$, operator or position).", $where, $path, json_encode($name)));
                }
            }
            if (count($names) > $maxDepth) {
                throw new InvalidConfigurationException(sprintf("%s: nested target path '%s' has %d segments, more than nested_targets.max_depth (%d).", $where, $path, count($names), $maxDepth));
            }
            $paths[$path] = new NestedTargetPath($path, self::resolve($where, $path, $names, $sourceClass, $method, $modelTarget, $modelOnTarget));
        }

        return array_values($paths);
    }

    /**
     * Throw when a write would reach more target documents than the fan-out budget.
     *
     * @param  list<NestedTargetPath>  $paths
     * @param  list<int|string>  $targetIds
     *
     * @throws NestedTargetBudgetExceededException
     * @throws InvalidConfigurationException
     */
    public static function assertBudget(string $sourceClass, string $method, array $paths, array $targetIds): void
    {
        $budget = self::limit('max_targets', 500);
        $count = count(SyncHelper::uniqueIds($targetIds));
        if ($paths !== [] && $count > $budget) {
            throw new NestedTargetBudgetExceededException(sprintf("Relationship '%s' of %s would write the nested copies of %d target documents, more than nested_targets.max_targets (%d): nothing was written.", $method, $sourceClass, $count, $budget));
        }
    }

    /**
     * Refresh the copies of the source $sourceId at every path, in place, on the targets that hold one.
     *
     * @param  list<NestedTargetPath>  $paths
     * @param  array<array-key, MDModel>  $targets
     * @param  array<string, mixed>  $mini  the attributes of the mini model of the source
     *
     * @throws InvalidConfigurationException
     */
    public static function refresh(MDModel $targetModel, array $targets, array $paths, mixed $sourceId, array $mini): void
    {
        foreach ($paths as $path) {
            self::write($targetModel, $targets, $path, $sourceId, function (array $update, MongoGrammar $grammar) use ($mini) {
                $copy = $grammar->prepareFieldsForQuery($mini, false);
                if (! $update['many']) {
                    return ['$set' => [$update['field'] => $copy]];
                }

                return ['$set' => [$update['field'].'.$[c]' => $copy], 'arrayFilters' => [['c.ref_id' => $update['condition'][array_key_first($update['condition'])]]]];
            });
        }
    }

    /**
     * Remove the copies of the source $sourceId at every path: pulled from a list, null in place of a single copy.
     *
     * @param  list<NestedTargetPath>  $paths
     * @param  array<array-key, MDModel>  $targets
     *
     * @throws InvalidConfigurationException
     */
    public static function remove(MDModel $targetModel, array $targets, array $paths, mixed $sourceId): void
    {
        foreach ($paths as $path) {
            self::write($targetModel, $targets, $path, $sourceId, function (array $update) {
                if (! $update['many']) {
                    return ['$set' => [$update['field'] => null]];
                }

                return ['$pull' => [$update['field'] => ['ref_id' => $update['condition'][array_key_first($update['condition'])]]]];
            });
        }
    }

    /**
     * @param  list<string>  $names
     * @return non-empty-list<array{name: string, many: bool}>
     *
     * @throws InvalidConfigurationException
     */
    private static function resolve(string $where, string $path, array $names, string $sourceClass, string $method, string $modelTarget, string $modelOnTarget): array
    {
        $seen = [$sourceClass.'::'.$method.'->'.$modelTarget => true];
        $class = $modelTarget;
        $segments = [];
        foreach ($names as $name) {
            $relation = is_subclass_of($class, MDModel::class) ? ((new $class)->getMongoRelation()[$name] ?? null) : null;
            $type = $relation['type'] ?? null;
            $related = $relation['model'] ?? null;
            if (! (SyncHelper::is_EO($type) || SyncHelper::is_EM($type)) || ! is_string($related)) {
                throw new InvalidConfigurationException("{$where}: nested target path '{$path}': '{$name}' is not an EmbedsOne / EmbedsMany relationship declared by {$class}.");
            }
            $identity = $class.'::'.$name.'->'.$related;
            if (isset($seen[$identity])) {
                throw new InvalidConfigurationException("{$where}: nested target path '{$path}' is a cycle: it reaches {$identity} twice.");
            }
            $seen[$identity] = true;
            $segments[] = ['name' => $name, 'many' => SyncHelper::is_EM($type)];
            $class = $related;
        }
        if ($segments === [] || ! is_a($class, $modelOnTarget, true)) {
            throw new InvalidConfigurationException("{$where}: nested target path '{$path}' embeds {$class}, not modelOnTarget {$modelOnTarget}.");
        }

        return $segments;
    }

    /**
     * @throws InvalidConfigurationException
     */
    private static function limit(string $key, int $default): int
    {
        $value = config('laravel-mongo-auto-sync.nested_targets.'.$key, $default);
        if (! is_int($value) || $value < 1) {
            throw new InvalidConfigurationException(sprintf('laravel-mongo-auto-sync.nested_targets.%s must be a positive integer, got %s.', $key, json_encode($value)));
        }

        return $value;
    }

    /**
     * Run the update $build makes on the targets that still match the global scopes of the target model and hold a
     * copy of the source at $path, one updateMany per chunk of exact _id (with the session, collation and let of the
     * scoped query).
     *
     * @param  array<array-key, MDModel>  $targets
     * @param  callable(array{condition: array<string, mixed>, field: string, many: bool, arrayFilters: list<array<string, mixed>>}, MongoGrammar): array<string, mixed>  $build
     *
     * @throws InvalidConfigurationException
     */
    private static function write(MDModel $targetModel, array $targets, NestedTargetPath $path, mixed $sourceId, callable $build): void
    {
        $keys = [];
        foreach ($targets as $target) {
            $key = SyncHelper::exactKey($target);
            if ($key !== null) {
                $keys[$key instanceof ObjectId ? 'oid:'.$key : SyncHelper::idKey($key)] = $key;
            }
        }
        $refIds = SyncHelper::exactValues(SyncHelper::idVariants($sourceId));
        if ($keys === [] || $refIds === []) {
            return;
        }

        $base = SyncHelper::scopedOnce($targetModel->newQuery())->getQuery();
        $base = $base instanceof MongoQueryBuilder ? $base : throw new LogicException('Nested target sync requires a MongoDB query builder.');
        $grammar = $base->getGrammar();
        $grammar = $grammar instanceof MongoGrammar ? $grammar : throw new LogicException('Nested target sync requires the MongoDB query grammar.');
        $base->limit = null;
        $base->offset = null;
        $base->orders = null;

        $update = $path->update($refIds);
        $built = $build($update, $grammar);
        $arrayFilters = [...$update['arrayFilters'], ...(is_array($built['arrayFilters'] ?? null) ? $built['arrayFilters'] : [])];
        unset($built['arrayFilters']);
        $touch = self::touch($targetModel);
        if ($touch !== []) {
            $built['$set'] = (is_array($built['$set'] ?? null) ? $built['$set'] : []) + $grammar->prepareFieldsForQuery($touch);
        }

        foreach (IdBatch::chunks(array_values($keys)) as $chunk) {
            $written = clone $base;
            $written->wheres[] = ['type' => 'raw', 'sql' => SyncHelper::exactIdFilter($chunk) + $update['condition'], 'boolean' => 'and'];
            [$filter, $options] = SyncHelper::compiledFind($written);
            $options = array_intersect_key($options, array_flip(self::FILTER_OPTIONS));
            if ($arrayFilters !== []) {
                $options['arrayFilters'] = $arrayFilters;
            }
            $written->raw(fn (Collection $collection) => $collection->updateMany($filter, $built, $options));
        }
    }

    /**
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
