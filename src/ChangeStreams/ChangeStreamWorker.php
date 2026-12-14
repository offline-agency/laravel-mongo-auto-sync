<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Sleep;
use LogicException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Timestamp;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\RuntimeException as DriverRuntimeException;
use MongoDB\Driver\Exception\ServerException;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\ChangeStreamLeaseException;
use OfflineAgency\MongoAutoSync\Exceptions\ChangeStreamResyncRequiredException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use OfflineAgency\MongoAutoSync\Relationships\SyncStamp;
use Throwable;

/**
 * The change stream adapter behind mongo-sync:watch: one change stream on the database of an explicit allowlist of
 * source models, whose insert / update / replace / delete events are turned into the target sync the package performs
 * for its own writes (SyncTargetJob, run inline: the stored source is reloaded, the targets it references get its mini
 * model, the targets it stopped referencing lose it, every write stamped with the source revision).
 *
 * - Delivery: at-least-once. The resume token of an event is stored (ChangeStreamState) only after the targets of
 *   that event are written; a crash in between replays the event (the sync is idempotent). While idle, the
 *   post-batch resume token is stored, so a restart does not rescan filtered history.
 * - External writes (raw driver, other services) do not move the source revision that orders the copies
 *   (docs/4.x/concurrency.md). Before syncing one, the adapter gives the source document the next revision (and an
 *   incarnation when it has none), in a conditional update; that update comes back on the stream and is skipped.
 *   Writes through the model already carry a new revision and are synced as they are.
 * - Removed targets (move, replace, delete) are known only from the pre-image of the event (fullDocumentBeforeChange,
 *   collection option changeStreamPreAndPostImages, checked when the adapter starts). An event without the pre-image
 *   it needs stops the adapter with ChangeStreamResyncRequiredException instead of leaving copies behind silently.
 * - Events carry only what the sync reads: their ids, the names of the changed fields, the revision of the document
 *   and the references of its pre-image ($project in the stream), so a large document never makes an event larger
 *   than the 16 MB BSON limit.
 * - Transient errors (network, failover, resumable server errors) reopen the stream from the last stored token after
 *   an exponential backoff. A failed sync is retried (change_streams.event_attempts), then either stops the adapter
 *   without its checkpoint (on_failure 'stop') or is stored in change_streams.failed_collection and skipped
 *   (on_failure 'dead_letter').
 * - Drop / rename of a watched collection, dropDatabase, invalidate, and a resume token no longer in the oplog stop
 *   the adapter with ChangeStreamResyncRequiredException: run mongo-sync:analyse --fix, then restart with --reset.
 * - Loops: only the allowlisted source collections are watched, and an update that changes nothing but fields the
 *   sync itself writes on that collection (the methodOnTarget of a watched relation that targets it, the sync
 *   bookkeeping, updated_at) is skipped.
 *
 * Not supported (refused or reported when the adapter starts): tenant contexts (context_resolver), referenced
 * (HasOne / HasMany) children, nested targets, target_additional_data.
 *
 * @internal
 */
final class ChangeStreamWorker
{
    private const RESYNC = 'Reconcile the targets with mongo-sync:analyse --fix, then restart mongo-sync:watch with --reset.';

    /**
     * ChangeStreamFatalError (the resume token was not found), ChangeStreamHistoryLost.
     */
    private const HISTORY_LOST = [280, 286];

    /**
     * "The $changeStream stage is only supported on replica sets".
     */
    private const STANDALONE = 40573;

    /**
     * Server errors of a failover or an unreachable member, besides the errors labelled ResumableChangeStreamError /
     * RetryableWriteError: HostUnreachable, HostNotFound, NetworkTimeout, ShutdownInProgress, PrimarySteppedDown,
     * ExceededTimeLimit, SocketException, NotWritablePrimary, InterruptedAtShutdown, InterruptedDueToReplStateChange,
     * NotPrimaryNoSecondaryOk, NotPrimaryOrSecondary.
     */
    private const TRANSIENT_CODES = [6, 7, 89, 91, 189, 262, 9001, 10107, 11600, 11602, 13435, 13436];

    private const TYPEMAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private const OPERATIONS = ['insert', 'update', 'replace', 'delete', 'drop', 'rename', 'dropDatabase', 'invalidate'];

    private const ON_FAILURE = ['stop', 'dead_letter'];

    /**
     * @var array<string, class-string<MDModel>> source model by physical collection name
     */
    private array $models = [];

    /**
     * @var array<string, array<string, array<string, mixed>>> embedded relationships with a target, by collection
     */
    private array $relations = [];

    /**
     * @var array<string, array<string, true>> top-level fields written by the sync, by physical collection name
     */
    private array $syncFields = [];

    private MongoConnection $connection;

    private string $stateCollection;

    private string $failedCollection;

    private string $onFailure;

    private int $eventAttempts;

    private int $leaseSeconds;

    private ?int $reconnectAttempts;

    private int $backoffMs;

    private int $maxBackoffMs;

    private int $maxAwaitMs;

    private bool $checkPreImages;

    private ?ChangeStreamState $state = null;

    private mixed $token = null;

    private float $renewedAt = 0.0;

    private int $failures = 0;

    /**
     * @param  list<string>  $modelClasses
     * @param  Closure(string, string): void  $log  (level: info, warning or error; message)
     *
     * @throws InvalidConfigurationException
     */
    public function __construct(array $modelClasses, private readonly string $name, private readonly Closure $log)
    {
        if (SyncContext::resolver() !== null) {
            throw new InvalidConfigurationException('mongo-sync:watch does not support a context_resolver (tenant databases).');
        }
        if ($modelClasses === []) {
            throw new InvalidConfigurationException('No source model to watch: pass --model or set laravel-mongo-auto-sync.change_streams.models.');
        }
        $connectionName = null;
        foreach ($modelClasses as $class) {
            if (! is_subclass_of($class, MDModel::class)) {
                throw new InvalidConfigurationException("{$class} is not a model extending MDModel.");
            }
            $model = new $class;
            $connectionName ??= SyncContext::connectionName($model);
            $connection = $model->getConnection();
            if (SyncContext::connectionName($model) !== $connectionName || ! $connection instanceof MongoConnection) {
                throw new InvalidConfigurationException("{$class} is not on the MongoDB connection '{$connectionName}' of the other watched models: one adapter watches one database.");
            }
            $this->connection = $connection;
            $collection = $connection->getTablePrefix().$model->getTable();
            if (isset($this->models[$collection])) {
                throw new InvalidConfigurationException("{$class} and {$this->models[$collection]} share the collection {$collection}.");
            }
            $this->models[$collection] = $class;
            $this->relations[$collection] = self::relationsWithTarget($class);
            // the revision the adapter gives an external write comes back on the stream: never a change to sync
            $this->syncFields[$collection] = [MDModel::SYNC_REVISION => true, MDModel::SYNC_EPOCH => true];
            $updatedAt = $model->getUpdatedAtColumn();
            if ($updatedAt !== null) {
                $this->syncFields[$collection][$updatedAt] = true;
            }
        }
        $this->readOptions();
        foreach ([$this->stateCollection, $this->failedCollection] as $own) {
            if (isset($this->models[$own])) {
                throw new InvalidConfigurationException("The collection {$own} of mongo-sync:watch cannot be watched.");
            }
        }
        // the fields the sync writes on a watched collection: the copies of the watched relations that target it
        foreach ($this->models as $collectionOfSource => $class) {
            foreach ($this->relations[$collectionOfSource] as $relation) {
                $target = SyncContext::targetModel($class, SyncContext::connectionName(new $class), SyncHelper::toString($relation['modelTarget']));
                $collection = $target->getConnection()->getTablePrefix().$target->getTable();
                if (isset($this->syncFields[$collection])) {
                    $this->syncFields[$collection][SyncHelper::toString($relation['methodOnTarget'])] = true;
                    // the stamps of the copies (stale-write protection), written with them
                    $this->syncFields[$collection][MDModel::SYNC_REFS] = true;
                }
            }
        }
    }

    /**
     * @throws InvalidConfigurationException
     */
    private function readOptions(): void
    {
        $config = config('laravel-mongo-auto-sync.change_streams');
        $config = is_array($config) ? $config : [];
        $integer = function (string $key, ?int $default, int $min) use ($config): ?int {
            $value = array_key_exists($key, $config) ? $config[$key] : $default;
            $nullable = $key === 'reconnect_attempts';
            if ($value === null && $nullable) {
                return null;
            }
            if (! is_int($value) || $value < $min) {
                throw new InvalidConfigurationException("laravel-mongo-auto-sync.change_streams.{$key} must be an integer of at least {$min}".($nullable ? ' or null' : '').'.');
            }

            return $value;
        };
        $this->stateCollection = SyncHelper::toString($config['state_collection'] ?? 'mongo_sync_stream_state');
        $this->failedCollection = SyncHelper::toString($config['failed_collection'] ?? 'mongo_sync_stream_failures');
        $this->onFailure = SyncHelper::toString($config['on_failure'] ?? 'stop');
        if (! in_array($this->onFailure, self::ON_FAILURE, true)) {
            throw new InvalidConfigurationException("laravel-mongo-auto-sync.change_streams.on_failure must be 'stop' or 'dead_letter'.");
        }
        $this->eventAttempts = (int) $integer('event_attempts', 3, 1);
        $this->leaseSeconds = (int) $integer('lease_seconds', 30, 3);
        $this->reconnectAttempts = $integer('reconnect_attempts', 10, 0);
        $this->backoffMs = (int) $integer('backoff_ms', 500, 0);
        $this->maxBackoffMs = max($this->backoffMs, (int) $integer('max_backoff_ms', 30000, 0));
        $this->maxAwaitMs = (int) $integer('max_await_ms', 1000, 1);
        $this->checkPreImages = ($config['check_pre_images'] ?? true) !== false;
    }

    /**
     * The physical collections watched.
     *
     * @return list<string>
     */
    public function collections(): array
    {
        return array_keys($this->models);
    }

    /**
     * Watch until a stop condition: $maxEvents events processed, $timeout seconds passed, $shouldStop() true (a
     * signal) or $memoryMb exceeded; all null: forever. With $wait, a stream run by another process is waited for
     * (standing by) instead of refused.
     *
     * @param  (Closure(): bool)|null  $shouldStop
     * @return array{processed: int, skipped: int, failed: int, stopped: string}
     *
     * @throws ChangeStreamResyncRequiredException
     * @throws ChangeStreamLeaseException
     * @throws InvalidConfigurationException
     * @throws MongoAutoSyncException
     */
    public function run(?int $maxEvents, ?float $timeout, bool $reset, bool $wait = false, ?Closure $shouldStop = null, ?int $memoryMb = null): array
    {
        $deadline = $timeout === null ? null : microtime(true) + $timeout;
        $stop = function () use ($deadline, $shouldStop, $memoryMb): ?string {
            return match (true) {
                $shouldStop !== null && $shouldStop() => 'signal',
                $deadline !== null && microtime(true) >= $deadline => 'timeout',
                $memoryMb !== null && memory_get_usage(true) >= $memoryMb * 1024 * 1024 => 'memory',
                default => null,
            };
        };
        $result = ['processed' => 0, 'skipped' => 0, 'failed' => 0, 'stopped' => 'timeout'];

        try {
            $state = $this->state = new ChangeStreamState($this->connection->getCollection($this->stateCollection), $this->name, ChangeStreamState::ownerId());
            if (($stopped = $this->acquire($wait, $stop)) !== null) {
                return ['stopped' => $stopped] + $result;
            }
            try {
                if ($reset) {
                    $state->forget();
                }
                $this->preflight();
                $this->token = $state->token();
                ($this->log)('info', $this->token === null ? "Watching {$this->describe()} from now." : "Resuming {$this->describe()} after the stored resume token.");

                return $this->watch($maxEvents, $stop, $result);
            } finally {
                $state->release();
            }
        } catch (ServerException $exception) {
            throw match (true) {
                $exception->getCode() === self::STANDALONE => new InvalidConfigurationException('mongo-sync:watch needs a replica set or a sharded cluster: change streams are not available on a standalone server.'),
                in_array($exception->getCode(), self::HISTORY_LOST, true) => new ChangeStreamResyncRequiredException("The resume token of stream '{$this->name}' is no longer in the oplog: events were lost. ".self::RESYNC),
                default => $exception,
            };
        }
    }

    /**
     * Take the lease of the stream; with $wait, stand by until it is free or a stop condition.
     *
     * @param  Closure(): ?string  $stop
     * @return string|null null when acquired, else the stop condition met while standing by
     *
     * @throws ChangeStreamLeaseException
     */
    private function acquire(bool $wait, Closure $stop): ?string
    {
        $state = $this->state();
        $announced = false;
        while (($holder = $state->acquire($this->leaseSeconds)) !== null) {
            $owner = SyncHelper::toString($holder['owner'] ?? 'another process');
            if (! $wait) {
                throw new ChangeStreamLeaseException("Stream '{$this->name}' is run by {$owner}: start this process with --wait to stand by for it, or with another --name.");
            }
            if (! $announced) {
                ($this->log)('info', "Standing by: stream '{$this->name}' is run by {$owner}.");
                $announced = true;
            }
            Sleep::for(max(1, intdiv($this->leaseSeconds, 3)))->seconds();
            if (($stopped = $stop()) !== null) {
                return $stopped;
            }
        }
        $this->renewedAt = microtime(true);

        return null;
    }

    /**
     * Fail fast when a watched source with relationships has no pre-images (they are needed to clean the targets a
     * move, a replace or a delete leaves); report the relationships the adapter does not sync.
     *
     * @throws InvalidConfigurationException
     */
    private function preflight(): void
    {
        foreach ($this->models as $class) {
            $referenced = array_keys(array_filter((new $class)->getMongoRelation(), fn (array $relation) => SyncHelper::is_HO($relation['type'] ?? null) || SyncHelper::is_HM($relation['type'] ?? null)));
            if ($referenced !== []) {
                ($this->log)('warning', sprintf('%s: %s not synced by mongo-sync:watch (referenced children are written by the package only).', $class, implode(', ', $referenced)));
            }
        }
        if (! $this->checkPreImages) {
            return;
        }
        $needed = array_keys(array_filter($this->relations, fn (array $relations) => $relations !== []));
        if ($needed === []) {
            return;
        }
        $found = [];
        $missing = [];
        foreach ($this->connection->getDatabase()->listCollections(['filter' => ['name' => ['$in' => $needed]]]) as $info) {
            $found[] = $info->getName();
            $options = $info->getOptions();
            $preImages = is_array($options['changeStreamPreAndPostImages'] ?? null) ? $options['changeStreamPreAndPostImages'] : [];
            if (($preImages['enabled'] ?? false) !== true) {
                $missing[] = $info->getName();
            }
        }
        if ($missing !== []) {
            sort($missing);

            throw new InvalidConfigurationException(sprintf('Pre-images are not enabled on %1$s: without them the targets a move, a replace or a delete leaves cannot be cleaned. Run db.runCommand({collMod: "%2$s", changeStreamPreAndPostImages: {enabled: true}}) for each, or set change_streams.check_pre_images to false.', implode(', ', $missing), $missing[0]));
        }
        foreach (array_diff($needed, $found) as $collection) {
            ($this->log)('warning', "The collection {$collection} does not exist yet: enable changeStreamPreAndPostImages when it is created.");
        }
    }

    /**
     * Open the stream and process it, reopening it from the last stored token after a transient error.
     *
     * @param  Closure(): ?string  $stop
     * @param  array{processed: int, skipped: int, failed: int, stopped: string}  $result
     * @return array{processed: int, skipped: int, failed: int, stopped: string}
     *
     * @throws Throwable
     */
    private function watch(?int $maxEvents, Closure $stop, array $result): array
    {
        while (true) {
            try {
                return $this->stream($maxEvents, $stop, $result);
            } catch (Throwable $exception) {
                if (! self::isTransient($exception)) {
                    throw $exception;
                }
                $this->failures++;
                if ($this->reconnectAttempts !== null && $this->failures > $this->reconnectAttempts) {
                    ($this->log)('error', "Stream '{$this->name}' failed {$this->failures} times in a row: {$exception->getMessage()}");

                    throw $exception;
                }
                $delay = $this->backoff($this->failures);
                ($this->log)('warning', sprintf("Stream '%s' interrupted (%s): reopening it from the last checkpoint in %d ms (attempt %d).", $this->name, $exception->getMessage(), $delay, $this->failures));
                event(new ChangeStreamReconnecting($this->name, $this->failures, $delay, $exception));
                Sleep::for($delay)->milliseconds();
                if (($stopped = $stop()) !== null) {
                    return ['stopped' => $stopped] + $result;
                }
            }
        }
    }

    /**
     * @param  Closure(): ?string  $stop
     * @param  array{processed: int, skipped: int, failed: int, stopped: string}  $result  counters kept across reopenings
     * @return array{processed: int, skipped: int, failed: int, stopped: string}
     *
     * @throws Throwable
     */
    private function stream(?int $maxEvents, Closure $stop, array &$result): array
    {
        $state = $this->state();
        $options = ['fullDocumentBeforeChange' => 'whenAvailable', 'maxAwaitTimeMS' => $this->maxAwaitMs, 'typeMap' => self::TYPEMAP];
        if ($this->token !== null) {
            $options['resumeAfter'] = $this->token;
        }
        $stream = app(ChangeStreamOpener::class)->open($this->connection->getDatabase(), $this->pipeline(), $options);
        $stream->rewind();
        while (true) {
            if ($stream->valid()) {
                $event = SyncHelper::attributes((array) $stream->current());
                $this->renew(true);
                $outcome = $this->handle($event);
                if ($outcome !== 'synced') {
                    $result[$outcome]++;
                }
                $this->token = $event['_id'];
                $state->checkpoint($this->token, $this->collections(), self::eventTime($event), $this->leaseSeconds);
                $this->renewedAt = microtime(true);
                $result['processed']++;
                if ($maxEvents !== null && $result['processed'] >= $maxEvents) {
                    return ['stopped' => 'max-events'] + $result;
                }
            } elseif (($idle = $stream->getResumeToken()) !== null && $idle != $this->token) {
                // nothing of ours up to here: a restart resumes after it
                $this->token = $idle;
                $state->checkpoint($this->token, $this->collections(), null, $this->leaseSeconds);
                $this->renewedAt = microtime(true);
            } else {
                $this->renew(false);
            }
            if (($stopped = $stop()) !== null) {
                return ['stopped' => $stopped] + $result;
            }
            $stream->next();
            $this->failures = 0;
        }
    }

    /**
     * Extend the lease when a third of it has passed ($force: before an event, once a second has passed).
     *
     * @throws ChangeStreamLeaseException
     */
    private function renew(bool $force): void
    {
        $elapsed = microtime(true) - $this->renewedAt;
        if ($elapsed >= $this->leaseSeconds / 3 || ($force && $elapsed >= 1)) {
            $this->state()->renew($this->leaseSeconds);
            $this->renewedAt = microtime(true);
        }
    }

    /**
     * Process one event with its retries.
     *
     * @param  array<string, mixed>  $event
     * @return 'synced'|'skipped'|'failed' failed: stored in the failed collection (on_failure 'dead_letter')
     *
     * @throws Throwable
     */
    private function handle(array $event): string
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $synced = $this->process($event);
                event(new ChangeEventSynced($event, $this->modelOf($event)));

                return $synced ? 'synced' : 'skipped';
            } catch (ChangeStreamResyncRequiredException|ChangeStreamLeaseException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                if (self::isTransient($exception)) {
                    throw $exception; // the stream is reopened and the event replayed
                }
                $what = $this->describeEvent($event);
                if ($attempt < $this->eventAttempts) {
                    $delay = $this->backoff($attempt);
                    ($this->log)('warning', "The sync of {$what} failed ({$exception->getMessage()}): attempt {$attempt} of {$this->eventAttempts}, retrying in {$delay} ms.");
                    Sleep::for($delay)->milliseconds();

                    continue;
                }
                $deadLetter = $this->onFailure === 'dead_letter';
                event(new ChangeEventFailed($this->name, $event, $this->modelOf($event), $exception, $attempt, $deadLetter));
                if (! $deadLetter) {
                    ($this->log)('error', "The sync of {$what} failed after {$attempt} attempt(s): the stream stops at this event (on_failure 'stop').");

                    throw $exception;
                }
                $this->connection->getCollection($this->failedCollection)->insertOne([
                    'stream' => $this->name,
                    'token' => $event['_id'],
                    'operation' => $event['operationType'] ?? null,
                    'collection' => Arr::get($event, 'ns.coll'),
                    'document_key' => Arr::get($event, 'documentKey._id'),
                    'error' => $exception::class.': '.$exception->getMessage(),
                    'attempts' => $attempt,
                    'failed_at' => new UTCDateTime,
                ]);
                ($this->log)('warning', "The sync of {$what} failed after {$attempt} attempt(s): stored in {$this->failedCollection}, the stream goes on. Repair its targets with mongo-sync:analyse --fix.");

                return 'failed';
            }
        }
    }

    /**
     * Sync the targets of one change event; false when it was skipped (written by the sync itself).
     *
     * @param  array<string, mixed>  $event
     *
     * @throws ChangeStreamResyncRequiredException
     * @throws MongoAutoSyncException
     */
    private function process(array $event): bool
    {
        $operation = SyncHelper::toString($event['operationType'] ?? null);
        if (! in_array($operation, ['insert', 'update', 'replace', 'delete'], true)) {
            throw new ChangeStreamResyncRequiredException(sprintf("Stream '%s' was invalidated by a %s of %s. %s", $this->name, $operation, json_encode($event['ns'] ?? null), self::RESYNC));
        }
        $class = $this->modelOf($event);
        $collection = SyncHelper::toString(Arr::get($event, 'ns.coll'));
        $key = Arr::get($event, 'documentKey._id');
        $id = $key instanceof ObjectId ? (string) $key : (is_int($key) ? $key : SyncHelper::toString($key));

        $relations = $this->relations[$collection];
        $needsPreImage = $operation !== 'insert';
        $changed = [];
        if ($operation === 'update') {
            $description = Arr::get($event, 'updateDescription');
            $description = is_array($description) ? $description : [];
            $truncated = is_array($description['truncatedArrays'] ?? null) ? array_column($description['truncatedArrays'], 'field') : [];
            foreach ([...array_keys(is_array($description['updatedFields'] ?? null) ? $description['updatedFields'] : []), ...(is_array($description['removedFields'] ?? null) ? $description['removedFields'] : []), ...$truncated] as $field) {
                $changed[explode('.', SyncHelper::toString($field))[0]] = true;
            }
            if (array_diff_key($changed, $this->syncFields[$collection]) === []) {
                ($this->log)('info', "Skipped the update of {$collection} {$id}: only fields written by the sync changed.");

                return false;
            }
            // a reference can only have been removed when a relationship field changed
            $needsPreImage = array_intersect_key($changed, $relations) !== [];
        }
        $before = $event['fullDocumentBeforeChange'] ?? null;
        $before = is_array($before) ? SyncHelper::attributes($before) : null;
        if ($relations !== [] && $needsPreImage && $before === null) {
            throw new ChangeStreamResyncRequiredException(sprintf('The %s of %s %s may have removed references, but the event has no pre-image: enable changeStreamPreAndPostImages on the collection (collMod) so that the targets it no longer references can be cleaned. %s', $operation, $collection, $id, self::RESYNC));
        }
        if ($relations === []) {
            ($this->log)('info', "Synced the {$operation} of {$collection} {$id}.");

            return true;
        }

        if ($operation !== 'delete' && ! $this->writtenThroughModel($operation, $event, $changed, $before)) {
            $this->adopt($collection, $key, $before);
        }

        $source = $operation === 'delete' ? null : SyncHelper::whereExactKeys((new $class)->newQuery(), SyncHelper::idVariants($id))->first();
        $attributes = $source instanceof MDModel ? $source->getAttributes() : [];
        $epoch = SyncStamp::epochOf($attributes[MDModel::SYNC_EPOCH] ?? $before[MDModel::SYNC_EPOCH] ?? null);
        foreach ($relations as $method => $relation) {
            $current = SyncHelper::refIds($attributes[$method] ?? null);
            $removed = $before !== null ? SyncHelper::diffIds(SyncHelper::refIds($before[$method] ?? null), $current) : [];
            if ($current !== [] || $removed !== []) {
                (new SyncTargetJob($class, $id, $method, $relation, $current, $removed, sourceEpoch: $epoch))->handle();
            }
        }
        ($this->log)('info', "Synced the {$operation} of {$collection} {$id}.");

        return true;
    }

    /**
     * Whether the write of the event went through the model, which gives the document a new revision on every write.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, true>  $changed  top-level fields of an update
     * @param  array<string, mixed>|null  $before
     */
    private function writtenThroughModel(string $operation, array $event, array $changed, ?array $before): bool
    {
        $revision = Arr::get($event, 'fullDocument.'.MDModel::SYNC_REVISION);

        return match ($operation) {
            'update' => isset($changed[MDModel::SYNC_REVISION]),
            'insert' => is_int($revision),
            // the package never replaces a document: a replacement that kept or dropped the revision is external
            default => is_int($revision) && $revision > SyncStamp::revisionOf($before[MDModel::SYNC_REVISION] ?? null),
        };
    }

    /**
     * Give a source written outside the model the next revision (above the stored one and the one of its pre-image),
     * and an incarnation when it has none, so that its copies replace the ones of earlier states. Conditional on the
     * revision read: a concurrent write makes it read again; a document deleted meanwhile is left to its delete event.
     *
     * @param  array<string, mixed>|null  $before
     */
    private function adopt(string $collection, mixed $key, ?array $before): void
    {
        $documents = $this->connection->getCollection($collection);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $current = $documents->findOne(['_id' => $key], ['projection' => [MDModel::SYNC_REVISION => 1, MDModel::SYNC_EPOCH => 1], 'typeMap' => self::TYPEMAP]);
            if (! is_array($current)) {
                return;
            }
            $revision = $current[MDModel::SYNC_REVISION] ?? null;
            $next = max(SyncStamp::revisionOf($revision), SyncStamp::revisionOf($before[MDModel::SYNC_REVISION] ?? null)) + 1;
            $epoch = SyncStamp::epochOf($current[MDModel::SYNC_EPOCH] ?? null) ?? SyncStamp::epochOf($before[MDModel::SYNC_EPOCH] ?? null) ?? SyncStamp::newEpoch();
            if ($documents->updateOne(['_id' => $key, MDModel::SYNC_REVISION => $revision], ['$set' => [MDModel::SYNC_REVISION => $next, MDModel::SYNC_EPOCH => $epoch]])->getMatchedCount() === 1) {
                return;
            }
        }
    }

    /**
     * The stream pipeline: the allowlisted collections (and the events that end the stream), projected to what the
     * sync reads.
     *
     * @return list<array<string, mixed>>
     */
    private function pipeline(): array
    {
        $project = [
            '_id' => 1, 'operationType' => 1, 'ns' => 1, 'to' => 1, 'documentKey' => 1, 'clusterTime' => 1, 'wallTime' => 1,
            'updateDescription.removedFields' => 1,
            'updateDescription.truncatedArrays' => 1,
            // the names of the changed fields, not their values
            'updateDescription.updatedFields' => ['$arrayToObject' => ['$map' => [
                'input' => ['$objectToArray' => ['$ifNull' => ['$updateDescription.updatedFields', (object) []]]],
                'in' => ['k' => '$$this.k', 'v' => true],
            ]]],
        ];
        foreach (['fullDocument', 'fullDocumentBeforeChange'] as $document) {
            $project["{$document}.".MDModel::SYNC_REVISION] = 1;
            $project["{$document}.".MDModel::SYNC_EPOCH] = 1;
        }
        foreach ($this->relations as $relations) {
            foreach (array_keys($relations) as $method) {
                $project["fullDocumentBeforeChange.{$method}.ref_id"] = 1;
            }
        }

        return [
            ['$match' => [
                'operationType' => ['$in' => self::OPERATIONS],
                '$or' => [['ns.coll' => ['$in' => $this->collections()]], ['operationType' => ['$in' => ['dropDatabase', 'invalidate']]]],
            ]],
            ['$project' => $project],
        ];
    }

    /**
     * The state of the streams stored in the state collection, for mongo-sync:watch --status.
     *
     * @return list<array{name: string, collections: string, owner: string|null, lease_until: string|null, event_time: string|null, checkpoint_at: string|null, lag_seconds: float|null, failures: int}>
     */
    public function status(): array
    {
        $failures = $this->connection->getCollection($this->failedCollection);
        $rows = [];
        foreach ($this->connection->getCollection($this->stateCollection)->find([], ['sort' => ['_id' => 1], 'typeMap' => self::TYPEMAP]) as $state) {
            $state = SyncHelper::attributes((array) $state);
            $name = SyncHelper::toString($state['_id']);
            $leaseUntil = $state['lease_until'] ?? null;
            $eventTime = $state['event_time'] ?? null;
            $updatedAt = $state['updated_at'] ?? null;
            $leased = $leaseUntil instanceof UTCDateTime && $leaseUntil->toDateTime() > new DateTimeImmutable;
            $collections = is_array($state['collections'] ?? null) ? $state['collections'] : [];
            $rows[] = [
                'name' => $name,
                'collections' => implode(', ', array_map(fn (mixed $collection) => SyncHelper::toString($collection), $collections)),
                'owner' => $leased ? SyncHelper::toString($state['owner'] ?? null) : null,
                'lease_until' => $leased ? $leaseUntil->toDateTime()->format(DATE_ATOM) : null,
                'event_time' => $eventTime instanceof UTCDateTime ? $eventTime->toDateTime()->format(DATE_ATOM) : null,
                'checkpoint_at' => $updatedAt instanceof UTCDateTime ? $updatedAt->toDateTime()->format(DATE_ATOM) : null,
                // how long ago the last processed event was written (null before the first event)
                'lag_seconds' => $eventTime instanceof UTCDateTime ? round(microtime(true) - ((int) (string) $eventTime) / 1000, 3) : null,
                'failures' => $failures->countDocuments(['stream' => $name]),
            ];
        }

        return $rows;
    }

    /**
     * Transient: the stream can be reopened from the last checkpoint and the event replayed.
     */
    public static function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }
        if (! $exception instanceof DriverRuntimeException) {
            return false;
        }

        return $exception->hasErrorLabel('ResumableChangeStreamError')
            || $exception->hasErrorLabel('RetryableWriteError')
            || ($exception instanceof ServerException && in_array($exception->getCode(), self::TRANSIENT_CODES, true));
    }

    /**
     * Exponential backoff with jitter: about backoff_ms × 2^(attempt − 1), at most max_backoff_ms.
     */
    private function backoff(int $attempt): int
    {
        $delay = (int) min($this->maxBackoffMs, $this->backoffMs * 2 ** min(30, $attempt - 1));

        return $delay === 0 ? 0 : random_int(intdiv($delay, 2), $delay);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private static function eventTime(array $event): ?UTCDateTime
    {
        $wallTime = $event['wallTime'] ?? null;
        if ($wallTime instanceof UTCDateTime) {
            return $wallTime;
        }
        $clusterTime = $event['clusterTime'] ?? null;

        return $clusterTime instanceof Timestamp ? new UTCDateTime($clusterTime->getTimestamp() * 1000) : null;
    }

    private function state(): ChangeStreamState
    {
        return $this->state ?? throw new LogicException('The stream has no state before run().');
    }

    /**
     * @param  array<string, mixed>  $event
     * @return class-string<MDModel>
     */
    private function modelOf(array $event): string
    {
        return $this->models[SyncHelper::toString(Arr::get($event, 'ns.coll'))] ?? throw new LogicException('A change event of a collection that is not watched.');
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function describeEvent(array $event): string
    {
        $key = Arr::get($event, 'documentKey._id');

        return sprintf('the %s of %s %s', SyncHelper::toString($event['operationType'] ?? null), SyncHelper::toString(Arr::get($event, 'ns.coll')), $key instanceof ObjectId || is_scalar($key) ? (string) $key : (string) json_encode($key));
    }

    /**
     * The embedded relationships with a target of $class.
     *
     * @param  class-string<MDModel>  $class
     * @return array<string, array<string, mixed>>
     */
    private static function relationsWithTarget(string $class): array
    {
        return array_filter((new $class)->getMongoRelation(), fn (array $relation) => SyncHelper::hasTarget($relation) && (SyncHelper::is_EO($relation['type'] ?? null) || SyncHelper::is_EM($relation['type'] ?? null)));
    }

    private function describe(): string
    {
        return implode(', ', $this->collections()).' on '.$this->connection->getDatabaseName();
    }
}
