<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Console\Analyse\TargetReader;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Outbox\DurableSync;
use ReflectionClass;
use Throwable;

/**
 * Checks that every embedded reference with a target (EmbedsOne/EmbedsMany) points to an existing target
 * document that embeds the source back.
 *
 * Exit code 0 only when every supported check finished without anomalies or errors; 1 otherwise, also with
 * --fix (dispatching a repair job is not a new, clean scan). The scan reads the sources with a cursor, in pages,
 * and the targets of a page with batched queries (TargetReader): it is not a consistent snapshot, it does not
 * compare the embedded values, it does not look for orphan copies on the target side, and HasOne/HasMany
 * relations with a target are reported as unsupported.
 */
class AnalyseDatabase extends Command
{
    protected $signature = 'mongo-sync:analyse {--fix : Dispatch one SyncTargetJob per source document and relation with a missing back reference}';

    protected $description = 'Analyse database for relationship inconsistencies';

    /** Sources per page: the targets referenced by a page are read in batches. */
    private const PAGE_SOURCES = 100;

    /** References per page (a page is closed once it holds this many; one source is never split). */
    private const PAGE_REFERENCES = 1000;

    private int $anomalies = 0;

    private int $errors = 0;

    private int $dispatched = 0;

    /**
     * EmbedsOne targets a repair was dispatched for in this run: by "target model|inverse field", then by the
     * stored _id of the target, the source the repair embeds as "<source collection index>|<idKey of its key>".
     * One entry per EmbedsOne target repaired (an EmbedsMany inverse is never claimed), kept until the end of the run.
     *
     * @var array<string, array<string, string>>
     */
    private array $claimed = [];

    /**
     * The source collections of this run, by "connection|database|physical collection": their index in
     * $sourceClasses. Two model classes of one collection read the same documents: they share an index.
     *
     * @var array<string, int>
     */
    private array $sourceCollections = [];

    /**
     * The first model class analysed for each source collection, by index (named in conflict messages).
     *
     * @var list<string>
     */
    private array $sourceClasses = [];

    public function handle(): int
    {
        $this->anomalies = 0;
        $this->errors = 0;
        $this->dispatched = 0;
        $this->claimed = [];
        $this->sourceCollections = [];
        $this->sourceClasses = [];
        IdBatch::flushCollations();

        foreach ($this->discoverModels() as $modelClass) {
            $this->analyseModel($modelClass);
        }

        $this->line(sprintf(
            'Analysis finished: %d anomalies, %d errors, %d repair jobs dispatched.',
            $this->anomalies,
            $this->errors,
            $this->dispatched,
        ));

        return $this->anomalies === 0 && $this->errors === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Concrete MDModel classes under model_path (sub-directories keep their sub-namespace) and other_models,
     * without duplicates.
     *
     * @return list<class-string<MDModel>>
     */
    private function discoverModels(): array
    {
        $path = config('laravel-mongo-auto-sync.model_path');
        $namespace = config('laravel-mongo-auto-sync.model_namespace');

        $candidates = [];
        if (! is_string($path) || ! is_string($namespace) || ! is_dir($path)) {
            $this->reportError(sprintf('Invalid configuration: model_path "%s" is not a readable directory.', is_string($path) ? $path : get_debug_type($path)));
        } else {
            $phpFiles = 0;
            $candidates = $this->classesInDirectory($path, rtrim($namespace, '\\'), $phpFiles);
            if ($phpFiles > 0 && $candidates === []) {
                $this->reportError(sprintf('Invalid configuration: no class of namespace %s was found in model_path "%s".', $namespace, $path));
            }
        }

        $otherModels = config('laravel-mongo-auto-sync.other_models', []);
        if (! is_array($otherModels)) {
            $this->reportError('Invalid configuration: other_models must be an array.');
            $otherModels = [];
        }
        foreach ($otherModels as $key => $values) {
            if (! is_array($values) || ! isset($values['model_namespace']) || ! is_string($values['model_namespace'])) {
                $this->reportError(sprintf('Invalid configuration: other_models.%s must be an array with a model_namespace.', $key));

                continue;
            }
            $class = rtrim($values['model_namespace'], '\\').'\\'.Str::ucfirst((string) $key);
            if (! $this->classExists($class)) {
                $this->line(sprintf('Skipped other_models.%s: class %s does not exist.', $key, $class));

                continue;
            }
            $candidates[] = $class;
        }

        $models = [];
        foreach ($candidates as $class) {
            // only concrete MDModel classes: abstract classes and foreign classes are skipped
            if (! is_subclass_of($class, MDModel::class) || ! ($reflection = new ReflectionClass($class))->isInstantiable()) {
                continue;
            }
            // the declared name (case and leading backslash normalised) identifies a class once
            $models[$reflection->getName()] ??= $class;
        }

        return array_values($models);
    }

    /**
     * @return list<string>
     */
    private function classesInDirectory(string $path, string $namespace, int &$phpFiles): array
    {
        $entries = @scandir($path);
        if ($entries === false) {
            $this->reportError(sprintf('Invalid configuration: model_path "%s" cannot be read.', $path));

            return [];
        }

        $classes = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $file = $path.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($file)) {
                $classes = [...$classes, ...$this->classesInDirectory($file, $namespace.'\\'.$entry, $phpFiles)];
            } elseif (str_ends_with($entry, '.php')) {
                $phpFiles++;
                if ($this->classExists($class = $namespace.'\\'.substr($entry, 0, -4))) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * class_exists() that reports a class whose file cannot be loaded (for example a missing parent class).
     */
    private function classExists(string $class): bool
    {
        try {
            return class_exists($class);
        } catch (Throwable $e) {
            $this->reportError(sprintf('Invalid configuration: %s cannot be loaded: %s', ltrim($class, '\\'), $e->getMessage()));

            return false;
        }
    }

    /**
     * @param  class-string<MDModel>  $modelClass
     */
    private function analyseModel(string $modelClass): void
    {
        $this->line("Analysing {$modelClass}...");

        try {
            $relations = (new $modelClass)->getMongoRelation();
        } catch (Throwable $e) {
            $this->reportError(sprintf('Cannot read the relations of %s: %s', $modelClass, $e->getMessage()));

            return;
        }

        foreach ($relations as $method => $relation) {
            if (! SyncHelper::hasTarget($relation)) {
                continue;
            }
            $method = (string) $method;
            $type = $relation['type'] ?? null;
            if (! SyncHelper::is_EO($type) && ! SyncHelper::is_EM($type)) {
                $this->reportError(sprintf(
                    'Unsupported target: %s::%s has type %s; only EmbedsOne and EmbedsMany relations with a target can be analysed.',
                    $modelClass,
                    $method,
                    is_string($type) ? $type : get_debug_type($type),
                ));

                continue;
            }
            $modelTarget = $relation['modelTarget'] ?? null;
            $methodOnTarget = $relation['methodOnTarget'] ?? null;
            if (! is_string($modelTarget) || ! is_string($methodOnTarget) || ! is_subclass_of($modelTarget, MDModel::class)) {
                $this->reportError(sprintf('Invalid configuration: %s::%s needs modelTarget (an MDModel class) and methodOnTarget.', $modelClass, $method));

                continue;
            }

            try {
                $this->analyseRelation($modelClass, $method, $relation, $modelTarget, $methodOnTarget);
            } catch (Throwable $e) {
                $this->reportError(sprintf('Analysis of %s::%s failed: %s', $modelClass, $method, $e->getMessage()));
            }
        }
    }

    /**
     * @param  class-string<MDModel>  $modelClass
     * @param  array<string, mixed>  $relation
     * @param  class-string<MDModel>  $modelTarget
     */
    private function analyseRelation(string $modelClass, string $method, array $relation, string $modelTarget, string $methodOnTarget): void
    {
        $reader = new TargetReader($modelTarget, $methodOnTarget);
        if ($reader->fallbackReason !== null) {
            $this->line(sprintf('Per-reference reads for %s: %s.', $modelTarget, $reader->fallbackReason));
        }

        // sources are analysed in pages: the targets of a page are read in batches (see TargetReader)
        $page = [];
        $pageReferences = 0;
        foreach ($modelClass::query()->cursor() as $source) {
            $refIds = SyncHelper::refIds(Arr::get($source->getAttributes(), $method));
            $page[] = [$source, $refIds];
            $pageReferences += count($refIds);
            if (count($page) >= self::PAGE_SOURCES || $pageReferences >= self::PAGE_REFERENCES) {
                $this->analysePage($modelClass, $page, $reader, $method, $relation, $modelTarget, $methodOnTarget);
                $page = [];
                $pageReferences = 0;
            }
        }
        $this->analysePage($modelClass, $page, $reader, $method, $relation, $modelTarget, $methodOnTarget);
    }

    /**
     * @param  class-string<MDModel>  $modelClass
     * @param  list<array{0: MDModel, 1: list<int|string>}>  $page  sources with their references, in scan order
     * @param  array<string, mixed>  $relation
     * @param  class-string<MDModel>  $modelTarget
     */
    private function analysePage(string $modelClass, array $page, TargetReader $reader, string $method, array $relation, string $modelTarget, string $methodOnTarget): void
    {
        $isEO = SyncHelper::is_EO(Arr::get($relation, 'typeOnTarget', 'EmbedsMany'));
        $claimScope = $modelTarget.'|'.$methodOnTarget;
        $reader->prefetch(array_merge(...array_column($page, 1)), array_map(fn (array $entry) => SyncHelper::storedKey($entry[0]), $page));
        $collection = null;
        foreach ($page as [$source, $refIds]) {
            $collection ??= $this->sourceCollection($source, $modelClass);
            $sourceKey = SyncHelper::storedKey($source);
            // the source among the claims: its collection and its key (sources of two collections may share an _id)
            $claimant = $collection.'|'.SyncHelper::idKey($sourceKey);
            $sourceId = SyncHelper::toString($sourceKey);
            $repairTargets = [];
            $repairKeys = [];

            foreach ($refIds as $refId) {
                $target = $reader->lookup($refId, $sourceKey);
                if ($target === null) {
                    $this->reportAnomaly("Target not found: {$modelTarget} ID {$refId} referenced by {$modelClass} ID {$sourceId}");

                    continue;
                }

                [$embedsSource, $firstBackReference, $targetKey] = $target;
                if ($embedsSource) {
                    continue;
                }
                // an EmbedsOne inverse that holds another source, or that the repair dispatched for an earlier source
                // of this run fills (whether its job already ran or is still queued): --fix would only move the
                // conflict elsewhere, or two repairs would overwrite each other
                $claimedBy = $isEO ? ($this->claimed[$claimScope][$targetKey] ?? null) : null;
                // a model class that shares the collection of an earlier one analyses the same source again
                $claimedBy = $claimedBy !== $claimant ? $claimedBy : null;
                $holder = $isEO ? ($firstBackReference !== null ? $modelClass.' '.$firstBackReference : $this->claimantName($claimedBy)) : null;
                if ($holder !== null) {
                    $this->reportAnomaly("Conflict: {$modelClass} {$sourceId} links to {$modelTarget} {$refId}, which embeds {$holder} instead; not repaired.");

                    continue;
                }
                $this->reportAnomaly("Inconsistency: {$modelClass} {$sourceId} links to {$modelTarget} {$refId}, but target missing back reference.");
                $repairTargets[] = $refId;
                $repairKeys[] = $targetKey;
            }

            if ($repairTargets !== [] && $this->option('fix') && $this->dispatchRepair($source, $method, $relation, $repairTargets)) {
                // only an EmbedsOne inverse is claimed: an EmbedsMany one takes every source
                if ($isEO) {
                    $this->claimed[$claimScope] = ($this->claimed[$claimScope] ?? []) + array_fill_keys($repairKeys, $claimant);
                }
            }
        }
    }

    /**
     * The index of the physical collection of $source (connection, database, table prefix included).
     */
    private function sourceCollection(MDModel $source, string $modelClass): int
    {
        $connection = $source->getConnection();
        $table = $source->getTable();
        $collection = $connection instanceof MongoConnection ? $connection->getCollection($table)->getCollectionName() : $table;
        $identity = $connection->getName().'|'.$connection->getDatabaseName().'|'.$collection;
        if (! isset($this->sourceCollections[$identity])) {
            $this->sourceCollections[$identity] = count($this->sourceClasses);
            $this->sourceClasses[] = $modelClass;
        }

        return $this->sourceCollections[$identity];
    }

    /**
     * "<model class> <key>" of a claim, or null without one.
     */
    private function claimantName(?string $claimant): ?string
    {
        if ($claimant === null) {
            return null;
        }
        [$collection, $idKey] = explode('|', $claimant, 2);

        // idKey(): "int:<n>" or "string:<value>"
        return $this->sourceClasses[(int) $collection].' '.substr($idKey, strpos($idKey, ':') + 1);
    }

    /**
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $repairTargets  existing targets missing the back reference: deleted targets are never recreated
     */
    private function dispatchRepair(MDModel $source, string $method, array $relation, array $repairTargets): bool
    {
        try {
            DurableSync::dispatchFor($source, $method, $relation, $repairTargets, [], 'repair');
            $this->dispatched++;
            $this->line(sprintf('Repair job dispatched for %s %s (%s).', $source::class, SyncHelper::toString($source->getKey()), $method));

            return true;
        } catch (Throwable $e) {
            $this->reportError(sprintf('Repair job for %s %s (%s) could not be dispatched: %s', $source::class, SyncHelper::toString($source->getKey()), $method, $e->getMessage()));

            return false;
        }
    }

    private function reportAnomaly(string $message): void
    {
        $this->anomalies++;
        $this->warn($message);
    }

    private function reportError(string $message): void
    {
        $this->errors++;
        $this->error($message);
    }
}
