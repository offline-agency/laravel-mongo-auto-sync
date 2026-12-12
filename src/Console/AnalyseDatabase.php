<?php

namespace OfflineAgency\MongoAutoSync\Console;

use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Console\Analyse\TargetReader;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use ReflectionClass;
use Throwable;

/**
 * Checks that every embedded reference with a target (EmbedsOne/EmbedsMany) points to an existing target
 * document that embeds the source back; with --deep, also that the copy on the target matches its source (stale),
 * that a target holds one copy per source (duplicate) and that every copy on a target belongs to a source that links
 * to it (orphan).
 *
 * Exit codes: 0 when every supported check finished without anomalies or errors; 1 with anomalies or errors (also
 * with --fix: dispatching a repair job is not a new, clean scan); 2 for invalid options (nothing is read); 3 when the
 * scan found nothing but stopped at --limit (incomplete). The scan reads the sources with a cursor, in pages, and the
 * targets of a page with batched queries (TargetReader): it is not a consistent snapshot. HasOne/HasMany relations
 * with a target are reported as unsupported.
 *
 * --fix dispatches one SyncTargetJob per source document and relation (missing back references, and with --deep
 * stale and duplicate copies: the job rewrites the copy from the stored source); orphan copies are removed only with
 * --remove-orphans. --dry-run lists the jobs --fix would dispatch, with their targets, and dispatches nothing.
 * --format=json prints one JSON document with ids, counts, model and field names only (no stored value, no exception
 * message).
 */
class AnalyseDatabase extends Command
{
    protected $signature = 'mongo-sync:analyse
        {--fix : Dispatch one SyncTargetJob per source document and relation with a missing back reference (and, with --deep, a stale or duplicate copy)}
        {--dry-run : List the repair jobs --fix would dispatch, with their targets, without dispatching them}
        {--deep : Also compare the copies with their sources (stale, duplicate) and scan the targets for orphan copies}
        {--remove-orphans : With --fix --deep, also dispatch the jobs that remove orphan copies}
        {--model=* : Analyse only this source model class (repeatable)}
        {--ids= : Analyse only these source ids (comma-separated; needs --model)}
        {--limit= : Read at most this many source documents per relation (and target documents per orphan scan)}
        {--format=text : Output format: text or json}';

    protected $description = 'Analyse database for relationship inconsistencies';

    /** Exit code of a scan that found nothing but stopped at --limit. */
    public const INCOMPLETE = 3;

    /** Sources per page: the targets referenced by a page are read in batches. */
    private const PAGE_SOURCES = 100;

    /** References per page (a page is closed once it holds this many; one source is never split). */
    private const PAGE_REFERENCES = 1000;

    private int $anomalies = 0;

    private int $errors = 0;

    private int $dispatched = 0;

    private int $planned = 0;

    private bool $truncated = false;

    private bool $json = false;

    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<array<string, mixed>> */
    private array $findings = [];

    /** @var list<array<string, mixed>> */
    private array $repairs = [];

    /** @var list<array<string, mixed>> */
    private array $errorList = [];

    /** @var list<int|string>|null the source ids of --ids */
    private ?array $ids = null;

    private ?int $limit = null;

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

    /** @var list<class-string<MDModel>> the models analysed by this run */
    private array $analysedClasses = [];

    /**
     * The target lists the analysed relations write, for the orphan scan: by "target model|inverse field".
     *
     * @var array<string, array{0: class-string<MDModel>, 1: string}>
     */
    private array $targetLists = [];

    public function handle(): int
    {
        $this->anomalies = $this->errors = $this->dispatched = $this->planned = 0;
        $this->truncated = false;
        $this->counts = ['sources' => 0, 'references' => 0, 'targets' => 0];
        $this->findings = $this->repairs = $this->errorList = [];
        $this->claimed = [];
        $this->sourceCollections = [];
        $this->sourceClasses = [];
        $this->targetLists = [];
        $this->analysedClasses = [];
        $this->ids = null;
        $this->limit = null;
        IdBatch::flushCollations();

        $format = $this->option('format');
        $this->json = $format === 'json';
        $models = $this->validateOptions($format);
        if ($models === null) {
            return $this->finish(self::INVALID);
        }

        foreach ($models === [] ? $this->discoverModels() : $models as $modelClass) {
            $this->analyseModel($modelClass);
        }
        if ($this->option('deep')) {
            $writers = $this->writersOf($models === [] ? null : $this->discoverModels(report: false));
            foreach ($this->targetLists as $scope => [$modelTarget, $methodOnTarget]) {
                $this->scanOrphans($modelTarget, $methodOnTarget, $writers[$scope] ?? []);
            }
        }

        if ($this->anomalies > 0 || $this->errors > 0) {
            return $this->finish(self::FAILURE);
        }

        return $this->finish($this->truncated ? self::INCOMPLETE : self::SUCCESS);
    }

    /**
     * The --model classes ([] = every discovered model), or null when an option is invalid (reported).
     *
     * @return list<class-string<MDModel>>|null
     */
    private function validateOptions(mixed $format): ?array
    {
        if ($format !== 'text' && $format !== 'json') {
            $this->json = false;

            return $this->invalid('Invalid --format: expected text or json.');
        }
        $limit = $this->option('limit');
        if ($limit !== null) {
            if (! is_string($limit) || ! ctype_digit($limit) || (int) $limit < 1) {
                return $this->invalid('Invalid --limit: expected a positive integer.');
            }
            $this->limit = (int) $limit;
        }
        if ($this->option('remove-orphans') && ! $this->option('deep')) {
            return $this->invalid('--remove-orphans needs --deep (orphan copies are found by the deep scan).');
        }

        $models = [];
        $requested = $this->option('model');
        foreach (is_array($requested) ? $requested : [] as $class) {
            $class = ltrim(SyncHelper::toString($class), '\\');
            if (! $this->classExists($class, report: false) || ! is_subclass_of($class, MDModel::class) || ! (new ReflectionClass($class))->isInstantiable()) {
                return $this->invalid(sprintf('Invalid --model: %s is not a concrete MDModel class.', $class));
            }
            $models[(new ReflectionClass($class))->getName()] = $class;
        }

        $ids = $this->option('ids');
        if ($ids !== null) {
            if ($models === []) {
                return $this->invalid('--ids needs --model: ids are read from the given model classes.');
            }
            $parsed = array_values(array_filter(array_map('trim', explode(',', SyncHelper::toString($ids))), fn (string $id) => $id !== ''));
            if ($parsed === []) {
                return $this->invalid('Invalid --ids: expected a comma-separated list of ids.');
            }
            // a numeric id names the integer key too
            $this->ids = SyncHelper::uniqueIds(array_merge(...array_map(fn (string $id) => ctype_digit($id) ? [$id, (int) $id] : [$id], $parsed)));
        }

        return array_values($models);
    }

    /**
     * @return null
     */
    private function invalid(string $message)
    {
        $this->errorList[] = ['type' => 'invalid_option', 'message' => $message];
        if (! $this->json) {
            $this->error($message);
        }

        return null;
    }

    private function finish(int $code): int
    {
        if (! $this->json) {
            if ($code === self::INVALID) {
                return $code;
            }
            if ($this->truncated) {
                $this->warn(sprintf('Scan incomplete: --limit=%d reached before the end of a collection.', $this->limit));
            }
            $this->line($this->option('dry-run')
                ? sprintf('Analysis finished: %d anomalies, %d errors, %d repair jobs planned (dry run: nothing dispatched).', $this->anomalies, $this->errors, $this->planned)
                : sprintf('Analysis finished: %d anomalies, %d errors, %d repair jobs dispatched.', $this->anomalies, $this->errors, $this->dispatched));

            return $code;
        }

        $byType = [];
        foreach ($this->findings as $finding) {
            $type = SyncHelper::toString($finding['type']);
            $byType[$type] = ($byType[$type] ?? 0) + 1;
        }
        ksort($byType);
        $this->output->writeln((string) json_encode([
            'status' => match ($code) {
                self::SUCCESS => 'clean',
                self::INVALID => 'invalid',
                self::INCOMPLETE => 'incomplete',
                default => $this->errors > 0 ? 'error' : 'anomalies',
            },
            'exit_code' => $code,
            'complete' => $code !== self::INVALID && ! $this->truncated,
            'options' => [
                'fix' => (bool) $this->option('fix'),
                'dry_run' => (bool) $this->option('dry-run'),
                'deep' => (bool) $this->option('deep'),
                'remove_orphans' => (bool) $this->option('remove-orphans'),
                'models' => array_values(array_map(fn ($model) => ltrim(SyncHelper::toString($model), '\\'), (array) $this->option('model'))),
                'ids' => $this->ids === null ? null : count($this->ids),
                'limit' => $this->limit,
            ],
            'counts' => $this->counts + [
                'anomalies' => $this->anomalies,
                'errors' => $this->errors,
                'repairs_planned' => $this->planned,
                'repairs_dispatched' => $this->dispatched,
                'findings' => (object) $byType,
            ],
            'findings' => $this->findings,
            'repairs' => $this->repairs,
            'errors' => $this->errorList,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));

        return $code;
    }

    /**
     * Concrete MDModel classes under model_path (sub-directories keep their sub-namespace) and other_models,
     * without duplicates. Without $report, configuration problems are not reported (the orphan scan of a --model run
     * only looks for the other writers of a target list).
     *
     * @return list<class-string<MDModel>>
     */
    private function discoverModels(bool $report = true): array
    {
        $path = config('laravel-mongo-auto-sync.model_path');
        $namespace = config('laravel-mongo-auto-sync.model_namespace');

        $candidates = [];
        if (! is_string($path) || ! is_string($namespace) || ! is_dir($path)) {
            $this->reportError(sprintf('Invalid configuration: model_path "%s" is not a readable directory.', is_string($path) ? $path : get_debug_type($path)), ['type' => 'configuration'], $report);
        } else {
            $phpFiles = 0;
            $candidates = $this->classesInDirectory($path, rtrim($namespace, '\\'), $phpFiles, $report);
            if ($phpFiles > 0 && $candidates === []) {
                $this->reportError(sprintf('Invalid configuration: no class of namespace %s was found in model_path "%s".', $namespace, $path), ['type' => 'configuration'], $report);
            }
        }

        $otherModels = config('laravel-mongo-auto-sync.other_models', []);
        if (! is_array($otherModels)) {
            $this->reportError('Invalid configuration: other_models must be an array.', ['type' => 'configuration'], $report);
            $otherModels = [];
        }
        foreach ($otherModels as $key => $values) {
            if (! is_array($values) || ! isset($values['model_namespace']) || ! is_string($values['model_namespace'])) {
                $this->reportError(sprintf('Invalid configuration: other_models.%s must be an array with a model_namespace.', $key), ['type' => 'configuration'], $report);

                continue;
            }
            $class = rtrim($values['model_namespace'], '\\').'\\'.Str::ucfirst((string) $key);
            if (! $this->classExists($class, $report)) {
                if ($report) {
                    $this->say(sprintf('Skipped other_models.%s: class %s does not exist.', $key, $class));
                }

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
    private function classesInDirectory(string $path, string $namespace, int &$phpFiles, bool $report): array
    {
        $entries = @scandir($path);
        if ($entries === false) {
            $this->reportError(sprintf('Invalid configuration: model_path "%s" cannot be read.', $path), ['type' => 'configuration'], $report);

            return [];
        }

        $classes = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $file = $path.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($file)) {
                $classes = [...$classes, ...$this->classesInDirectory($file, $namespace.'\\'.$entry, $phpFiles, $report)];
            } elseif (str_ends_with($entry, '.php')) {
                $phpFiles++;
                if ($this->classExists($class = $namespace.'\\'.substr($entry, 0, -4), $report)) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * class_exists() that reports a class whose file cannot be loaded (for example a missing parent class).
     */
    private function classExists(string $class, bool $report = true): bool
    {
        try {
            return class_exists($class);
        } catch (Throwable $e) {
            $this->reportError(sprintf('Invalid configuration: %s cannot be loaded: %s', ltrim($class, '\\'), $e->getMessage()), ['type' => 'configuration', 'model' => ltrim($class, '\\'), 'exception' => $e::class], $report);

            return false;
        }
    }

    /**
     * @param  class-string<MDModel>  $modelClass
     */
    private function analyseModel(string $modelClass): void
    {
        $this->say("Analysing {$modelClass}...");
        $this->analysedClasses[] = $modelClass;

        try {
            $relations = (new $modelClass)->getMongoRelation();
        } catch (Throwable $e) {
            $this->reportError(sprintf('Cannot read the relations of %s: %s', $modelClass, $e->getMessage()), ['type' => 'configuration', 'model' => $modelClass, 'exception' => $e::class]);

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
                ), ['type' => 'unsupported', 'model' => $modelClass, 'relation' => $method]);

                continue;
            }
            $modelTarget = $relation['modelTarget'] ?? null;
            $methodOnTarget = $relation['methodOnTarget'] ?? null;
            if (! is_string($modelTarget) || ! is_string($methodOnTarget) || ! is_subclass_of($modelTarget, MDModel::class)) {
                $this->reportError(sprintf('Invalid configuration: %s::%s needs modelTarget (an MDModel class) and methodOnTarget.', $modelClass, $method), ['type' => 'configuration', 'model' => $modelClass, 'relation' => $method]);

                continue;
            }
            $this->targetLists[$modelTarget.'|'.$methodOnTarget] = [$modelTarget, $methodOnTarget];

            try {
                $this->analyseRelation($modelClass, $method, $relation, $modelTarget, $methodOnTarget);
            } catch (Throwable $e) {
                $this->reportError(sprintf('Analysis of %s::%s failed: %s', $modelClass, $method, $e->getMessage()), ['type' => 'analysis', 'model' => $modelClass, 'relation' => $method, 'exception' => $e::class]);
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
            $this->say(sprintf('Per-reference reads for %s: %s.', $modelTarget, $reader->fallbackReason));
        }

        // sources are analysed in pages: the targets of a page are read in batches (see TargetReader)
        $page = [];
        $pageReferences = 0;
        $query = $modelClass::query();
        if ($this->ids !== null) {
            $query = SyncHelper::whereIdIn($query, $this->ids);
        }
        if ($this->limit !== null) {
            $query->limit($this->limit + 1);
        }
        $read = 0;
        foreach ($query->cursor() as $source) {
            if ($this->limit !== null && ++$read > $this->limit) {
                $this->truncated = true;

                break;
            }
            $refIds = SyncHelper::refIds(Arr::get($source->getAttributes(), $method));
            $page[] = [$source, $refIds];
            $pageReferences += count($refIds);
            $this->counts['sources']++;
            $this->counts['references'] += count($refIds);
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
            $claimKeys = [];
            $expected = null;
            $finding = ['source_model' => $modelClass, 'relation' => $method, 'source_id' => $sourceKey, 'target_model' => $modelTarget];

            foreach ($refIds as $refId) {
                $target = $reader->lookup($refId, $sourceKey);
                if ($target === null) {
                    $this->reportAnomaly("Target not found: {$modelTarget} ID {$refId} referenced by {$modelClass} ID {$sourceId}", ['type' => 'missing_target'] + $finding + ['target_id' => $refId]);

                    continue;
                }

                [$embedsSource, $firstBackReference, $targetKey, $copies] = $target;
                if ($embedsSource) {
                    if ($this->option('deep') && $this->checkCopies($source, $relation, $copies, $expected, $finding + ['target_id' => $refId])) {
                        $repairTargets[] = $refId;
                    }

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
                    $this->reportAnomaly("Conflict: {$modelClass} {$sourceId} links to {$modelTarget} {$refId}, which embeds {$holder} instead; not repaired.", ['type' => 'conflict'] + $finding + ['target_id' => $refId]);

                    continue;
                }
                $this->reportAnomaly("Inconsistency: {$modelClass} {$sourceId} links to {$modelTarget} {$refId}, but target missing back reference.", ['type' => 'missing_copy'] + $finding + ['target_id' => $refId]);
                $repairTargets[] = $refId;
                $claimKeys[] = $targetKey;
            }

            if ($repairTargets !== [] && ($this->option('fix') || $this->option('dry-run')) && $this->repair($source, $method, $relation, $modelTarget, $repairTargets, [])) {
                // only an EmbedsOne inverse is claimed: an EmbedsMany one takes every source
                if ($isEO && $claimKeys !== []) {
                    $this->claimed[$claimScope] = ($this->claimed[$claimScope] ?? []) + array_fill_keys($claimKeys, $claimant);
                }
            }
        }
    }

    /**
     * --deep: report the copies of $source a target holds that are duplicated or differ from the mini model the
     * stored source builds. Returns whether the target needs a repair.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<array<array-key, mixed>>  $copies
     * @param  array<string, mixed>|null  $expected  the mini model of the source, built once per source
     *
     * @param-out array<string, mixed>  $expected
     *
     * @param  array<string, mixed>  $finding
     */
    private function checkCopies(MDModel $source, array $relation, array $copies, ?array &$expected, array $finding): bool
    {
        $repair = false;
        $label = implode(' ', array_map(SyncHelper::toString(...), [$finding['source_model'], $finding['source_id'], 'on', $finding['target_model'], $finding['target_id']]));
        if (count($copies) > 1) {
            $this->reportAnomaly(sprintf('Duplicate copies: %d copies of %s.', count($copies), $label), ['type' => 'duplicate'] + $finding + ['copies' => count($copies)]);
            $repair = true;
        }

        $expected ??= $this->expectedCopy($source, $relation);
        $fields = [];
        foreach ($copies as $copy) {
            foreach ($expected as $field => $value) {
                if (self::normalise($copy[$field] ?? null) !== self::normalise($value)) {
                    $fields[$field] = true;
                }
            }
        }
        if ($fields !== []) {
            $fields = array_keys($fields);
            sort($fields);
            $this->reportAnomaly(sprintf('Stale copy: %s differs from its source in: %s.', $label, implode(', ', $fields)), ['type' => 'stale'] + $finding + ['fields' => $fields]);
            $repair = true;
        }

        return $repair;
    }

    /**
     * The fields of the mini model the stored source builds (as SyncTargetJob builds it, without request data) that
     * the source stores: a field the source does not store comes from the target_additional_data of a write, which
     * the analyser cannot know, so it is not compared.
     *
     * @param  array<string, mixed>  $relation
     * @return array<string, mixed>
     */
    private function expectedCopy(MDModel $source, array $relation): array
    {
        $source = clone $source;
        $source->setMiniModels();
        $mini = $source->getEmbedModel(SyncHelper::toString($relation['modelOnTarget'] ?? null))->getAttributes();
        $stored = $source->getAttributes();
        $expected = [];
        foreach ($mini as $field => $value) {
            $field = (string) $field;
            $sourceField = $field === 'ref_id' ? $source->getKeyName() : $field;
            if (array_key_exists($sourceField, $stored) || ($field === 'ref_id' && array_key_exists('_id', $stored))) {
                $expected[$field] = $value;
            }
        }

        return $expected;
    }

    /**
     * A comparable form of a stored or built value: ObjectId, dates and embedded documents by value and type.
     */
    private static function normalise(mixed $value): mixed
    {
        if ($value instanceof ObjectId) {
            return ['$oid' => (string) $value];
        }
        if ($value instanceof UTCDateTime) {
            return ['$date' => (int) (string) $value];
        }
        if ($value instanceof DateTimeInterface) {
            return ['$date' => (int) $value->format('Uv')];
        }
        if ($value instanceof Model) {
            $value = $value->getAttributes();
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        $normalised = array_map(self::normalise(...), $value);
        if (! array_is_list($normalised)) {
            ksort($normalised);
        }

        return $normalised;
    }

    /**
     * The relations that write each target list: by "target model|inverse field", the source model and the relation.
     * $models are the models to look at besides the analysed ones (null: the analysed ones are every model).
     *
     * @param  list<class-string<MDModel>>|null  $models
     * @return array<string, list<array{0: class-string<MDModel>, 1: string, 2: array<string, mixed>}>>
     */
    private function writersOf(?array $models): array
    {
        $writers = [];
        $classes = array_unique([...$this->analysedClasses, ...($models ?? [])]);
        foreach ($classes as $modelClass) {
            try {
                $relations = (new $modelClass)->getMongoRelation();
            } catch (Throwable) {
                continue; // reported by the forward scan when the model is analysed
            }
            foreach ($relations as $method => $relation) {
                $type = $relation['type'] ?? null;
                if (! SyncHelper::hasTarget($relation) || (! SyncHelper::is_EO($type) && ! SyncHelper::is_EM($type)) || ! is_string($relation['modelTarget'] ?? null) || ! is_string($relation['methodOnTarget'] ?? null)) {
                    continue;
                }
                $writers[$relation['modelTarget'].'|'.$relation['methodOnTarget']][] = [$modelClass, (string) $method, $relation];
            }
        }

        return $writers;
    }

    /**
     * --deep: the copies on the targets of $modelTarget::$methodOnTarget whose source does not exist or does not link
     * to the target (orphans). A copy belongs to any of the $writers relations.
     *
     * @param  class-string<MDModel>  $modelTarget
     * @param  list<array{0: class-string<MDModel>, 1: string, 2: array<string, mixed>}>  $writers
     */
    private function scanOrphans(string $modelTarget, string $methodOnTarget, array $writers): void
    {
        if ($writers === []) {
            return;
        }
        $this->say("Scanning {$modelTarget}::{$methodOnTarget} for orphan copies...");

        try {
            $query = $modelTarget::query()->setEagerLoads([]);
            if ($this->ids !== null) {
                $query->getQuery()->wheres[] = ['type' => 'raw', 'sql' => [$methodOnTarget.'.ref_id' => ['$in' => SyncHelper::idVariantsOf($this->ids)]], 'boolean' => 'and'];
            }
            if ($this->limit !== null) {
                $query->limit($this->limit + 1);
            }
            $page = [];
            $read = 0;
            foreach ($query->cursor() as $target) {
                if ($this->limit !== null && ++$read > $this->limit) {
                    $this->truncated = true;

                    break;
                }
                $this->counts['targets']++;
                $page[] = $target;
                if (count($page) >= self::PAGE_SOURCES) {
                    $this->orphansOfPage($modelTarget, $methodOnTarget, $writers, $page);
                    $page = [];
                }
            }
            $this->orphansOfPage($modelTarget, $methodOnTarget, $writers, $page);
        } catch (Throwable $e) {
            $this->reportError(sprintf('Orphan scan of %s::%s failed: %s', $modelTarget, $methodOnTarget, $e->getMessage()), ['type' => 'analysis', 'model' => $modelTarget, 'relation' => $methodOnTarget, 'exception' => $e::class]);
        }
    }

    /**
     * @param  class-string<MDModel>  $modelTarget
     * @param  list<array{0: class-string<MDModel>, 1: string, 2: array<string, mixed>}>  $writers
     * @param  list<MDModel>  $page
     */
    private function orphansOfPage(string $modelTarget, string $methodOnTarget, array $writers, array $page): void
    {
        $copies = [];
        foreach ($page as $target) {
            $copies[] = [$target, SyncHelper::refIds(Arr::get($target->getAttributes(), $methodOnTarget))];
        }
        $refIds = SyncHelper::uniqueIds(array_merge([], ...array_column($copies, 1)));
        if ($refIds === []) {
            return;
        }

        // the targets each source of the copies links to, by writer: "<writer index>|<idKey of the source key>"
        $links = [];
        foreach ($writers as $index => [$sourceClass, $method]) {
            foreach (IdBatch::chunks($refIds) as $chunk) {
                foreach (SyncHelper::whereIdIn($sourceClass::query()->setEagerLoads([]), $chunk)->get() as $source) {
                    $links[$index.'|'.SyncHelper::idKey(SyncHelper::storedKey($source))] = SyncHelper::refIds(Arr::get($source->getAttributes(), $method));
                }
            }
        }

        foreach ($copies as [$target, $sources]) {
            $targetKey = SyncHelper::storedKey($target);
            foreach ($sources as $refId) {
                $exists = false;
                $linked = false;
                foreach (array_keys($writers) as $index) {
                    $linksOf = $links[$index.'|'.SyncHelper::idKey($refId)] ?? null;
                    $exists = $exists || $linksOf !== null;
                    $linked = $linked || ($linksOf !== null && SyncHelper::intersectIds([$targetKey], $linksOf) !== []);
                }
                if ($linked) {
                    continue;
                }
                [$sourceClass, $method, $relation] = $writers[0];
                $this->reportAnomaly(sprintf(
                    "Orphan copy: %s %s holds in '%s' a copy of %s %s, which %s.",
                    $modelTarget,
                    SyncHelper::toString($targetKey),
                    $methodOnTarget,
                    $sourceClass,
                    SyncHelper::toString($refId),
                    $exists ? 'does not link to it' : 'does not exist',
                ), ['type' => 'orphan', 'source_model' => $sourceClass, 'relation' => $method, 'source_id' => $refId, 'target_model' => $modelTarget, 'target_id' => $targetKey, 'source_exists' => $exists]);
                if ($this->option('remove-orphans') && ($this->option('fix') || $this->option('dry-run'))) {
                    // the job reloads the source and removes the copy from the targets it does not link to
                    $stub = new $sourceClass;
                    $stub->setRawAttributes([$stub->getKeyName() => $refId, '_id' => $refId]);
                    $this->repair($stub, $method, $relation, $modelTarget, [], [$targetKey]);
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
     * Dispatch (or, with --dry-run, only list) the SyncTargetJob that writes the copy of $source on $upsert and
     * removes it from $remove.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $upsert  existing targets: deleted targets are never recreated
     * @param  list<int|string>  $remove
     */
    private function repair(MDModel $source, string $method, array $relation, string $modelTarget, array $upsert, array $remove): bool
    {
        $sourceKey = SyncHelper::storedKey($source);
        $sourceId = SyncHelper::toString($sourceKey);
        $targets = $upsert !== [] ? $upsert : $remove;
        $action = $upsert !== [] ? 'sync' : 'remove';
        $entry = ['action' => $action, 'source_model' => $source::class, 'source_id' => $sourceKey, 'relation' => $method, 'target_model' => $modelTarget, 'target_ids' => $targets];
        $what = $action === 'sync'
            ? sprintf('rewrites the copy of %s %s (%s) on %s %s', $source::class, $sourceId, $method, $modelTarget, implode(', ', array_map(SyncHelper::toString(...), $targets)))
            : sprintf('removes the copy of %s %s (%s) from %s %s', $source::class, $sourceId, $method, $modelTarget, implode(', ', array_map(SyncHelper::toString(...), $targets)));

        if ($this->option('dry-run')) {
            $this->planned++;
            $this->repairs[] = $entry + ['dispatched' => false];
            $this->say("Would dispatch a repair job that {$what}.");

            return true;
        }

        try {
            SyncTargetJob::dispatchFor($source, $method, $relation, $upsert, $remove);
            $this->dispatched++;
            $this->planned++;
            $this->repairs[] = $entry + ['dispatched' => true];
            $this->say($action === 'sync'
                ? sprintf('Repair job dispatched for %s %s (%s).', $source::class, $sourceId, $method)
                : sprintf('Repair job dispatched that %s.', $what));

            return true;
        } catch (Throwable $e) {
            $this->reportError(sprintf('Repair job for %s %s (%s) could not be dispatched: %s', $source::class, $sourceId, $method, $e->getMessage()), ['type' => 'dispatch', 'model' => $source::class, 'relation' => $method, 'source_id' => $sourceKey, 'exception' => $e::class]);

            return false;
        }
    }

    /**
     * A line of the text output (not printed with --format=json).
     */
    private function say(string $message): void
    {
        if (! $this->json) {
            $this->line($message);
        }
    }

    /**
     * @param  array<string, mixed>  $finding  ids, counts and names only
     */
    private function reportAnomaly(string $message, array $finding): void
    {
        $this->anomalies++;
        $this->findings[] = $finding;
        if (! $this->json) {
            $this->warn($message);
        }
    }

    /**
     * @param  array<string, mixed>  $error  ids, names and the exception class only (no exception message)
     */
    private function reportError(string $message, array $error, bool $report = true): void
    {
        if (! $report) {
            return;
        }
        $this->errors++;
        $this->errorList[] = $error + (isset($error['exception']) ? [] : ['message' => $message]);
        if (! $this->json) {
            $this->error($message);
        }
    }
}
