<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

use Closure;
use Illuminate\Support\Arr;
use LogicException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\ServerException;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\ChangeStreamResyncRequiredException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;

/**
 * The change stream adapter behind mongo-sync:watch (experimental): one change stream on the database of an
 * explicit allowlist of source models, whose insert / update / replace / delete events are turned into the target
 * sync the package performs for its own writes (SyncTargetJob, run inline: the stored source is reloaded, the
 * targets it references get its mini model, the targets it stopped referencing lose it).
 *
 * - The resume token of an event is stored (collection change_streams.state_collection, one document per --name)
 *   only after the targets of that event are written: a crash in between replays the event on the next start
 *   (at-least-once; the sync is idempotent, so a replayed or duplicate event writes the same copies). While idle,
 *   the post-batch resume token is stored, so a restart does not rescan filtered history.
 * - Targets the source stopped referencing (move, replace, delete) are known only from the pre-image of the event
 *   (fullDocumentBeforeChange, collection option changeStreamPreAndPostImages). Without it the event stops the
 *   adapter with ChangeStreamResyncRequiredException instead of leaving copies behind silently.
 * - Drop / rename of a watched collection, dropDatabase, invalidate, and a resume token no longer in the oplog stop
 *   the adapter with ChangeStreamResyncRequiredException: run mongo-sync:analyse --fix, then restart with --reset.
 * - Loops: only the allowlisted source collections are watched, and an update that changes nothing but fields the
 *   sync itself writes on that collection (the methodOnTarget of a watched relation that targets it, updated_at) is
 *   skipped.
 *
 * Not supported: tenant contexts (context_resolver), referenced (HasOne / HasMany) children, nested targets.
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

    private const TYPEMAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private const OPERATIONS = ['insert', 'update', 'replace', 'delete', 'drop', 'rename', 'dropDatabase', 'invalidate'];

    /**
     * @var array<string, class-string<MDModel>> source model by physical collection name
     */
    private array $models = [];

    /**
     * @var array<string, array<string, true>> top-level fields written by the sync, by physical collection name
     */
    private array $syncFields = [];

    private MongoConnection $connection;

    private string $stateCollection;

    /**
     * @param  list<string>  $modelClasses
     * @param  Closure(string): void  $log
     *
     * @throws InvalidConfigurationException
     */
    public function __construct(array $modelClasses, private readonly string $name, private readonly Closure $log)
    {
        if (SyncContext::resolver() !== null) {
            throw new InvalidConfigurationException('mongo-sync:watch does not support a context_resolver (tenant databases) yet.');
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
            $this->syncFields[$collection] ??= [];
            $updatedAt = $model->getUpdatedAtColumn();
            if ($updatedAt !== null) {
                $this->syncFields[$collection][$updatedAt] = true;
            }
        }
        $this->stateCollection = SyncHelper::toString(config('laravel-mongo-auto-sync.change_streams.state_collection', 'mongo_sync_stream_state'));
        if (isset($this->models[$this->stateCollection])) {
            throw new InvalidConfigurationException("The state collection {$this->stateCollection} cannot be watched.");
        }
        // the fields the sync writes on a watched collection: the copies of the watched relations that target it
        foreach ($this->models as $class) {
            foreach (self::relationsWithTarget($class) as $relation) {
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
     * The physical collections watched.
     *
     * @return list<string>
     */
    public function collections(): array
    {
        return array_keys($this->models);
    }

    /**
     * Watch until $maxEvents events are processed or $timeout seconds have passed (both null: forever).
     *
     * @return array{processed: int, skipped: int}
     *
     * @throws ChangeStreamResyncRequiredException
     * @throws InvalidConfigurationException
     * @throws MongoAutoSyncException
     */
    public function run(?int $maxEvents, ?float $timeout, bool $reset): array
    {
        $state = $this->connection->getCollection($this->stateCollection);
        if ($reset) {
            $state->deleteOne(['_id' => $this->name]);
        }
        $checkpoint = $state->findOne(['_id' => $this->name], ['typeMap' => self::TYPEMAP]);
        $token = is_array($checkpoint) ? ($checkpoint['token'] ?? null) : null;
        ($this->log)($token === null ? "Watching {$this->describe()} from now." : "Resuming {$this->describe()} after the stored resume token.");

        $options = ['fullDocumentBeforeChange' => 'whenAvailable', 'maxAwaitTimeMS' => 500, 'typeMap' => self::TYPEMAP];
        if ($token !== null) {
            $options['resumeAfter'] = $token;
        }
        $pipeline = [['$match' => [
            'operationType' => ['$in' => self::OPERATIONS],
            '$or' => [['ns.coll' => ['$in' => $this->collections()]], ['operationType' => ['$in' => ['dropDatabase', 'invalidate']]]],
        ]]];

        $deadline = $timeout === null ? null : microtime(true) + $timeout;
        $processed = 0;
        $skipped = 0;
        try {
            $stream = app(ChangeStreamOpener::class)->open($this->connection->getDatabase(), $pipeline, $options);
            $stream->rewind();
            while (true) {
                if ($stream->valid()) {
                    $event = SyncHelper::attributes((array) $stream->current());
                    $synced = $this->process($event);
                    $skipped += $synced ? 0 : 1;
                    event(new ChangeEventSynced($event, $this->modelOf($event)));
                    $token = $event['_id'];
                    $this->store($state, $token);
                    $processed++;
                    if ($maxEvents !== null && $processed >= $maxEvents) {
                        break;
                    }
                } elseif (($idle = $stream->getResumeToken()) !== null && $idle != $token) {
                    // nothing of ours up to here: a restart resumes after it
                    $token = $idle;
                    $this->store($state, $token);
                }
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
                $stream->next();
            }
        } catch (ServerException $exception) {
            throw match (true) {
                $exception->getCode() === self::STANDALONE => new InvalidConfigurationException('mongo-sync:watch needs a replica set or a sharded cluster: change streams are not available on a standalone server.'),
                in_array($exception->getCode(), self::HISTORY_LOST, true) => new ChangeStreamResyncRequiredException("The resume token of stream '{$this->name}' is no longer in the oplog: events were lost. ".self::RESYNC),
                default => $exception,
            };
        }

        return ['processed' => $processed, 'skipped' => $skipped];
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

        $relations = self::relationsWithTarget($class);
        $needsPreImage = $operation !== 'insert';
        if ($operation === 'update') {
            $changed = [];
            $description = Arr::get($event, 'updateDescription');
            $description = is_array($description) ? $description : [];
            $truncated = is_array($description['truncatedArrays'] ?? null) ? array_column($description['truncatedArrays'], 'field') : [];
            foreach ([...array_keys(is_array($description['updatedFields'] ?? null) ? $description['updatedFields'] : []), ...(is_array($description['removedFields'] ?? null) ? $description['removedFields'] : []), ...$truncated] as $field) {
                $changed[explode('.', SyncHelper::toString($field))[0]] = true;
            }
            if (array_diff_key($changed, $this->syncFields[$collection]) === []) {
                ($this->log)("Skipped the update of {$collection} {$id}: only fields written by the sync changed.");

                return false;
            }
            // a reference can only have been removed when a relationship field changed
            $needsPreImage = array_intersect_key($changed, $relations) !== [];
        }
        $before = $event['fullDocumentBeforeChange'] ?? null;
        if ($relations !== [] && $needsPreImage && ! is_array($before)) {
            throw new ChangeStreamResyncRequiredException(sprintf('The %s of %s %s may have removed references, but the event has no pre-image: enable changeStreamPreAndPostImages on the collection (collMod) so that the targets it no longer references can be cleaned. %s', $operation, $collection, $id, self::RESYNC));
        }

        $source = $operation === 'delete' ? null : SyncHelper::whereExactKeys((new $class)->newQuery(), SyncHelper::idVariants($id))->first();
        $attributes = $source instanceof MDModel ? $source->getAttributes() : [];
        foreach ($relations as $method => $relation) {
            $current = SyncHelper::refIds($attributes[$method] ?? null);
            $removed = is_array($before) ? SyncHelper::diffIds(SyncHelper::refIds($before[$method] ?? null), $current) : [];
            if ($current !== [] || $removed !== []) {
                (new SyncTargetJob($class, $id, $method, $relation, $current, $removed))->handle();
            }
        }
        ($this->log)("Synced the {$operation} of {$collection} {$id}.");

        return true;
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
     * The embedded relationships with a target of $class.
     *
     * @param  class-string<MDModel>  $class
     * @return array<string, array<string, mixed>>
     */
    private static function relationsWithTarget(string $class): array
    {
        return array_filter((new $class)->getMongoRelation(), fn (array $relation) => SyncHelper::hasTarget($relation) && (SyncHelper::is_EO($relation['type'] ?? null) || SyncHelper::is_EM($relation['type'] ?? null)));
    }

    private function store(Collection $state, mixed $token): void
    {
        $state->updateOne(['_id' => $this->name], ['$set' => ['token' => $token, 'collections' => $this->collections(), 'updated_at' => new UTCDateTime]], ['upsert' => true]);
    }

    private function describe(): string
    {
        return implode(', ', $this->collections()).' on '.$this->connection->getDatabaseName();
    }
}
