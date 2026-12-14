<?php

namespace OfflineAgency\MongoAutoSync\Traits;

use DateTime;
use Exception;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Exceptions\DurableSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Helpers\SyncLimits;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use OfflineAgency\MongoAutoSync\Nested\NestedTargetSyncJob;
use OfflineAgency\MongoAutoSync\Observers\MongoAutoSyncObserver;
use OfflineAgency\MongoAutoSync\Outbox\DurableSync;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlanner;
use OfflineAgency\MongoAutoSync\Relationships\SyncStamp;
use RuntimeException;
use stdClass;
use Throwable;

trait MainMongoTrait
{
    /**
     * @return void
     */
    public static function bootMainMongoTrait()
    {
        // observe() instantiates the model: it must run after booting (Laravel 13 forbids it during boot)
        static::whenBooted(fn () => static::observe(MongoAutoSyncObserver::class));
    }

    /**
     * @var bool
     */
    protected $has_partial_request;

    /**
     * Ownership conditions added to the filter of this instance's update and delete queries (referenced children
     * written on behalf of a parent, see withWriteConstraint()).
     *
     * @var list<EloquentBuilder<MDModel>>
     */
    private array $writeConstraints = [];

    /**
     * Whether the running storeWithSync() creates the document: it has no stored relationship to keep.
     */
    protected bool $storesNewDocument = false;

    /**
     * Set by processAllRelationships() when a listener cancelled the save of the document.
     */
    private bool $syncCancelled = false;

    /**
     * What destroyWithSync() deletes with the document (referenced children, target copies): run once the
     * "deleting" listeners let the delete go on, right before the document itself is deleted.
     *
     * @var (callable(): void)|null
     */
    private $pendingDeleteCascade = null;

    /**
     * Number of withoutTargetSync() scopes open on this instance.
     */
    private int $targetSyncDisabledDepth = 0;

    /**
     * Number of withCoalescedTargetSync() scopes open on this instance.
     */
    private int $coalescingDepth = 0;

    /**
     * Target sync recorded by the observer while coalescing, per relation: the union of the destinations to
     * clean and whether a save changed the source.
     *
     * @var array<string, array{relation: array<string, mixed>, removed: list<int|string>, changed: bool}>
     */
    private array $pendingTargetSync = [];

    /**
     * @var Request|null
     */
    protected $request;

    /**
     * @var array<string, mixed>|null
     */
    protected $target_additional_data;

    /**
     * @var Request|null
     */
    protected $partial_generated_request;

    /**
     * @var array<string, mixed>|null
     */
    protected $options;

    /**
     * @var array<int, array<string, mixed>>|null
     */
    protected $tempEM;

    /**
     * @param  array<string, mixed>  $additionalData
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $target_additional_data
     * @return static
     *
     * @throws MongoAutoSyncException
     */
    public function storeWithSync(Request $request, array $additionalData = [], array $options = [], array $target_additional_data = [])
    {
        $this->logSyncDebug('storeWithSync started for model: '.get_class($this));

        // the request, options and target_additional_data of this call do not outlive it: a later save() of this
        // instance (background sync) must not dispatch them (see syncContext())
        $context = $this->syncContext();
        try {
            $cancelled = $this->runSyncOperation($options, function () use ($request, $additionalData, $options, $target_additional_data) {
                $this->initDataForSync($request, $additionalData, $options, $target_additional_data);
                $this->validateRelationshipRequest($request, $this->getHasPartialRequest());
                $this->storesNewDocument = ! $this->exists;
                try {
                    $this->withTargetSyncOption($options, fn () => $this->withCoalescedTargetSync(function () use ($request, $options) {
                        $this->fillAllItems($request, 'add');
                        $this->processAllRelationships($request, 'add', '', '', $options);
                    }));
                } finally {
                    $this->storesNewDocument = false;
                }
            });

            // Dispatch the creation event
            if (! $cancelled) {
                $this->fireModelEvent('storeWithSync');
            }
        } finally {
            $this->restoreSyncContext($context);
        }

        $fresh = $this->fresh();
        if ($fresh === null) {
            return $this;
        }

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $additionalData
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $target_additional_data
     * @return static
     *
     * @throws MongoAutoSyncException
     */
    public function updateWithSync(Request $request, array $additionalData = [], array $options = [], array $target_additional_data = [])
    {
        $this->logSyncDebug('updateWithSync started for model: '.get_class($this).' with ID: '.SyncHelper::toString($this->getKey()));

        // the request, options and target_additional_data of this call do not outlive it: a later save() of this
        // instance (background sync) must not dispatch them (see syncContext())
        $context = $this->syncContext();
        try {
            $cancelled = $this->runSyncOperation($options, function () use ($request, $additionalData, $options, $target_additional_data) {
                $this->initDataForSync($request, $additionalData, $options, $target_additional_data);
                $this->validateRelationshipRequest($request, $this->getHasPartialRequest());
                $this->withTargetSyncOption($options, fn () => $this->withCoalescedTargetSync(function () use ($request, $options) {
                    $this->fillAllItems($request, 'update');
                    $this->processAllRelationships($request, 'update', '', '', $options);
                }));
            });

            // Dispatch the update event
            if (! $cancelled) {
                $this->fireModelEvent('updateWithSync');
            }
        } finally {
            $this->restoreSyncContext($context);
        }

        $fresh = $this->fresh();
        if ($fresh === null) {
            return $this;
        }

        return $fresh;
    }

    /**
     * Run $operation with the target sync of THIS model instance disabled: the source and its own (embedded and
     * referenced) relationships are written and every Eloquent / package event fires, but no target document is
     * written and no SyncTargetJob is dispatched for this instance (plain save() included). Other models saved
     * inside the operation keep syncing; scopes nest and are restored after exceptions. Jobs queued by earlier
     * operations are not cancelled.
     *
     * @template TReturn
     *
     * @param  callable(static): TReturn  $operation
     * @return TReturn
     */
    public function withoutTargetSync(callable $operation): mixed
    {
        $this->targetSyncDisabledDepth++;

        try {
            return $operation($this);
        } finally {
            $this->targetSyncDisabledDepth--;
        }
    }

    /**
     * Run $operation adding the conditions of $owner (a query of the relation that owns this model) to the filter
     * of every update and delete of this instance: when the model no longer satisfies them, the write matches no
     * document instead of overwriting or deleting it.
     *
     * @template TReturn
     *
     * @param  EloquentBuilder<MDModel>  $owner
     * @param  callable(static): TReturn  $operation
     * @return TReturn
     */
    public function withWriteConstraint(EloquentBuilder $owner, callable $operation): mixed
    {
        $this->writeConstraints[] = $owner;

        try {
            return $operation($this);
        } finally {
            array_pop($this->writeConstraints);
        }
    }

    /**
     * @param  EloquentBuilder<static>  $query
     * @return EloquentBuilder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        $key = $this->getKeyForSaveQuery();
        if ($this->writeConstraints !== [] && is_string($key)) {
            // a referenced child with a string _id, written with the options of its relation: laravel-mongodb would
            // cast a 24-hex key to an ObjectId (and write its ObjectId twin, or nothing), and a case-insensitive
            // collation of the relation would match another child whose _id differs by case
            $query->getQuery()->wheres[] = ['type' => 'raw', 'sql' => SyncHelper::exactIdFilter([$key]), 'boolean' => 'and'];
        } else {
            parent::setKeysForSaveQuery($query);
        }
        $filterOptions = [];
        foreach ($this->writeConstraints as $owner) {
            $query->mergeConstraintsFrom($owner);
            // the options that change what the conditions match ($expr variables, collation) go with them
            $filterOptions += Builder::filterOptionsOf($owner);
        }
        if ($query instanceof Builder) {
            $query->withFilterOptions($filterOptions);
            if ($this->writeConstraints !== []) {
                // the write itself is the check: matching no document throws before the "after" events fire
                $query->requireMatch();
            } elseif (array_key_exists(MDModel::SYNC_REVISION, $this->getOriginal()) || $this->isSyncSource()) {
                // a document with a revision, or a source of target sync (whose copies are stamped with it, a
                // document written before 4.2 included), gets a new one on every write, wherever it is written from
                $query->incrementRevision();
            }
        }

        return $query;
    }

    /**
     * Whether this model is a source of target sync: an EmbedsOne / EmbedsMany relationship with a target. Its
     * documents carry a revision (MDModel::SYNC_REVISION, 1 on insert, incremented by every write through the
     * model) and an incarnation (MDModel::SYNC_EPOCH, set on insert), which stamp the copies written on its targets
     * (see docs/4.x/concurrency.md).
     */
    public function isSyncSource(): bool
    {
        $relations = $this->mongoRelation ?? [];
        foreach (is_array($relations) ? $relations : [] as $relation) {
            if (is_array($relation) && SyncHelper::hasTarget(SyncHelper::attributes($relation)) && (SyncHelper::is_EO($relation['type'] ?? null) || SyncHelper::is_EM($relation['type'] ?? null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritdoc}
     *
     * A source of target sync is inserted with its first revision and a new incarnation (see isSyncSource()).
     *
     * @param  EloquentBuilder<static>  $query
     * @return bool
     */
    protected function performInsert(EloquentBuilder $query)
    {
        if ($this->isSyncSource()) {
            $attributes = $this->getAttributes();
            if (! is_int($attributes[MDModel::SYNC_REVISION] ?? null)) {
                $this->setAttribute(MDModel::SYNC_REVISION, 1);
            }
            if (SyncStamp::epochOf($attributes[MDModel::SYNC_EPOCH] ?? null) === null) {
                $this->setAttribute(MDModel::SYNC_EPOCH, SyncStamp::newEpoch());
            }
        }

        return parent::performInsert($query);
    }

    /**
     * The stamp of the state this instance just saved, for its target writes: null when the stored document no longer
     * holds the revision this instance holds (another write of the source came in between: its stored state, not this
     * instance, is what the targets must get) or no longer exists.
     */
    public function savedSyncStamp(): ?SyncStamp
    {
        $key = SyncHelper::exactKey($this);
        // @phpstan-ignore argument.type (laravel-mongodb's whereRaw() accepts a filter array)
        $stored = $key === null ? null : $this->newQueryWithoutScopes()->toBase()->whereRaw(SyncHelper::exactIdFilter([$key]))->first([MDModel::SYNC_REVISION, MDModel::SYNC_EPOCH]);
        $stored = is_object($stored) ? get_object_vars($stored) : $stored;
        if (! is_array($stored) || ($stored[MDModel::SYNC_REVISION] ?? null) !== ($this->getAttributes()[MDModel::SYNC_REVISION] ?? null)) {
            return null;
        }

        return SyncStamp::of($stored);
    }

    public function targetSyncEnabled(): bool
    {
        return $this->targetSyncDisabledDepth === 0;
    }

    /**
     * Run $operation dispatching at most one SyncTargetJob per relation of THIS instance (background sync): the
     * saves made inside are recorded and, when the outermost scope ends, one job per relation carries the
     * destinations of the final stored state and the union of every destination left on the way. storeWithSync()
     * and updateWithSync() run in such a scope. When $operation throws, the work already persisted is still
     * dispatched before the exception is rethrown. The record lives in memory only: it is not a durable outbox.
     *
     * @template TReturn
     *
     * @param  callable(static): TReturn  $operation
     * @return TReturn
     */
    public function withCoalescedTargetSync(callable $operation): mixed
    {
        $this->coalescingDepth++;

        try {
            return $operation($this);
        } finally {
            if (--$this->coalescingDepth === 0) {
                $this->flushCoalescedTargetSync();
            }
        }
    }

    public function isCoalescingTargetSync(): bool
    {
        return $this->coalescingDepth > 0;
    }

    /**
     * Called by the observer instead of dispatching while a coalescing scope is open.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $removed
     */
    public function recordTargetSync(string $method, array $relation, array $removed, bool $changed): void
    {
        $pending = $this->pendingTargetSync[$method] ?? ['relation' => $relation, 'removed' => [], 'changed' => false];
        $this->pendingTargetSync[$method] = [
            'relation' => $relation,
            'removed' => SyncHelper::uniqueIds([...$pending['removed'], ...$removed]),
            'changed' => $pending['changed'] || $changed,
        ];
    }

    private function flushCoalescedTargetSync(): void
    {
        $pending = $this->pendingTargetSync;
        $this->pendingTargetSync = [];

        foreach ($pending as $method => $entry) {
            $current = SyncHelper::refIds(Arr::get($this->getAttributes(), $method));
            $removed = SyncHelper::diffIds($entry['removed'], $current);
            if ($removed !== [] || ($entry['changed'] && $current !== [])) {
                DurableSync::dispatchFor($this, $method, $entry['relation'], $current, $removed, 'save');
                NestedTargetSyncJob::dispatchFor($this, $method, $entry['relation'], $current, $removed);
            }
        }
    }

    /**
     * Run a storeWithSync() / updateWithSync() operation (with its 'transaction' option) and report whether a
     * saving / creating / updating listener cancelled it. The document is saved once, before any target copy or
     * referenced child is written, so a cancelled operation has written nothing: the instance gets back the state
     * it had before the call (no half-built embedded list stays in memory to be saved later), and a retry on the
     * same instance starts from the stored state.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws InvalidConfigurationException
     */
    private function runSyncOperation(array $options, callable $operation): bool
    {
        $state = $this->syncState();
        $this->syncCancelled = false;
        // a cancelled save aborts the transaction the operation runs in, before it commits: the writes made before
        // the save (the documents of embedded mini models with relationships of their own) are rolled back. The
        // signal carries no transient error label, so the transaction is not retried
        $cancelled = new RuntimeException('The synchronised write was cancelled by a model event listener.');
        try {
            $this->withTransactionOption($options, function () use ($operation, $cancelled) {
                $this->syncCancelled = false;
                $operation();
                if ($this->wasSyncCancelled()) {
                    throw $cancelled;
                }
            }, ($options['sync_targets'] ?? true) !== false);
        } catch (Throwable $exception) {
            if ($exception !== $cancelled) {
                throw $exception;
            }
        }
        if (! $this->syncCancelled) {
            return false;
        }

        $this->syncCancelled = false;
        $this->restoreSyncState($state);

        return true;
    }

    /**
     * The per-call context of storeWithSync() / updateWithSync(): the request and its additional data, the options,
     * the target_additional_data, the partial request flags, the temporary embedded list and the mini models built
     * from them. Restored when the call ends (success, cancel or exception), so that none of it is reused by a later
     * plain save() of the instance (the observer dispatches SyncTargetJob with the target_additional_data of the
     * instance) or by a later call.
     *
     * @return array{request: Request|null, targetAdditionalData: array<string, mixed>|null, options: array<string, mixed>|null, partialRequest: Request|null, hasPartialRequest: bool, tempEM: array<int, array<string, mixed>>|null, miniModels: array<string, MDModel>|null}
     */
    private function syncContext(): array
    {
        return [
            'request' => $this->request,
            'targetAdditionalData' => $this->target_additional_data,
            'options' => $this->options,
            'partialRequest' => $this->partial_generated_request,
            'hasPartialRequest' => $this->has_partial_request,
            'tempEM' => $this->tempEM,
            'miniModels' => $this->mini_models,
        ];
    }

    /**
     * @param  array{request: Request|null, targetAdditionalData: array<string, mixed>|null, options: array<string, mixed>|null, partialRequest: Request|null, hasPartialRequest: bool, tempEM: array<int, array<string, mixed>>|null, miniModels: array<string, MDModel>|null}  $context
     */
    private function restoreSyncContext(array $context): void
    {
        $this->request = $context['request'];
        $this->target_additional_data = $context['targetAdditionalData'];
        $this->options = $context['options'];
        $this->partial_generated_request = $context['partialRequest'];
        $this->has_partial_request = $context['hasPartialRequest'];
        $this->tempEM = $context['tempEM'];
        $this->mini_models = $context['miniModels'];
    }

    /**
     * Whether the save of the running operation was cancelled (set by processAllRelationships()).
     */
    private function wasSyncCancelled(): bool
    {
        return $this->syncCancelled;
    }

    /**
     * @return array{bool, bool, array<string, mixed>, array<string, mixed>, array<string, mixed>}
     */
    private function syncState(): array
    {
        // the raw original: getOriginal() applies the accessors (an ObjectId key would come back as a string)
        return [$this->exists, $this->wasRecentlyCreated, $this->getAttributes(), $this->getRawOriginal(), $this->getChanges()];
    }

    /**
     * @param  array{bool, bool, array<string, mixed>, array<string, mixed>, array<string, mixed>}  $state
     */
    private function restoreSyncState(array $state): void
    {
        [$this->exists, $this->wasRecentlyCreated, $attributes, $original, $changes] = $state;
        $this->setRawAttributes($original, true);
        $this->setRawAttributes($attributes);
        $this->changes = $changes;
    }

    /**
     * Run $operation honouring the 'transaction' option of storeWithSync() / updateWithSync() / destroyWithSync()
     * (default false): in one MongoDB transaction on this model's connection, so the document, its referenced
     * children and the synchronous target writes on that connection are committed or rolled back together.
     * Inside a transaction the caller opened, $operation joins it. A transient transaction error retries the whole
     * operation (3 attempts), each from the state this instance had before the first one. Transactions need a
     * replica set or a sharded cluster: on a standalone server the server's error is thrown and nothing is written.
     * With durable sync ($durable: the operation syncs targets), the operation runs in a transaction even without
     * the option, so that the outbox intents it records are committed with it (DurableSync::requiresTransaction()).
     *
     * @param  array<string, mixed>  $options
     *
     * @throws InvalidConfigurationException
     * @throws DurableSyncException
     */
    private function withTransactionOption(array $options, callable $operation, bool $durable = false): void
    {
        $transaction = $options['transaction'] ?? false;
        if (! is_bool($transaction)) {
            throw new InvalidConfigurationException('The transaction option must be a boolean.');
        }
        if (! $transaction && $durable && DurableSync::requiresTransaction($this)) {
            $transaction = true;
        }
        if (! $transaction) {
            $operation();

            return;
        }
        $connection = $this->getConnection();
        if (! $connection instanceof MongoConnection) {
            throw new InvalidConfigurationException('The transaction option needs a MongoDB connection.');
        }
        // inside the caller's transaction: join it. The session decides, not transactionLevel(): laravel-mongodb
        // leaves the level at 1 after a transaction that failed
        if ($connection->getSession()?->isInTransaction() === true) {
            $operation();
        } else {
            $state = $this->syncState();
            try {
                $connection->transaction(function () use ($operation, $state) {
                    $this->restoreSyncState($state);
                    $operation();
                }, 3);
            } catch (Throwable $e) {
                // laravel-mongodb does not report the failed transaction to Laravel: its after-commit callbacks
                // (the queued SyncTargetJobs) would run at the next commit and its level would stay at 1
                $connection->rollBack();

                throw $e;
            }
        }
    }

    /**
     * Run $operation honouring the 'sync_targets' option of storeWithSync() / updateWithSync() (default true).
     *
     * @param  array<string, mixed>  $options
     *
     * @throws InvalidConfigurationException
     */
    private function withTargetSyncOption(array $options, callable $operation): void
    {
        $syncTargets = $options['sync_targets'] ?? true;
        if (! is_bool($syncTargets)) {
            throw new InvalidConfigurationException('The sync_targets option must be a boolean.');
        }

        $syncTargets ? $operation() : $this->withoutTargetSync($operation);
    }

    private function logSyncDebug(string $message): void
    {
        if (config('laravel-mongo-auto-sync.logging')) {
            Log::debug($message);
        }
    }

    /**
     * Checks the merged request (body + additionalData) before anything is written or dispatched:
     * a full request must contain every top-level relationship key (an explicit null, "" or "[]" counts
     * as present), and relationship payloads must hold a list of documents that reference documents only
     * by a plain id.
     * Partial requests leave omitted relationships unchanged, as full requests do with
     * `missing_relationships => keep`. This is not a recursive validation of nested relationships.
     *
     * @throws InvalidRequestException
     */
    private function validateRelationshipRequest(Request $request, bool $partial): void
    {
        foreach ($this->getMongoRelation() as $method => $relation) {
            $method = (string) $method;
            $type = SyncHelper::toString($relation['type'] ?? null);
            if (SyncHelper::is_HM($type) || SyncHelper::is_HO($type)) {
                ReferencedWritePlanner::assertStableLocalKey($this, $method, $relation, $this->nextLocalKeyValue($request, $relation));
            }
            if (! $request->has($method)) {
                if (! $partial && ! $this->keepsMissingRelationshipsByConfig()) {
                    throw new InvalidRequestException("Missing relationship '{$method}' in the request.");
                }
                // a relationship with a target the request omits refreshes the copies on its stored targets
                $this->assertTargetsPerWrite($method, $relation, SyncHelper::refIds($this->getRawOriginal($method)));

                continue;
            }
            $value = $request->input($method);
            SyncHelper::assertSafeRefIds($method, $value, SyncHelper::idKeysFor($relation['type'] ?? null));
            $documents = $value === null ? [] : SyncHelper::payloadDocuments($method, $value);
            SyncLimits::assertRelationshipItems($method, count($documents));
            $this->assertTargetsPerWrite($method, $relation, SyncHelper::refIds($documents));
            $this->validateEmbeddedRelationshipKeys($request, $method, $relation, $documents);
            if (SyncHelper::is_HM($type) || SyncHelper::is_HO($type)) {
                // reads only: ownership, writable fields, ids and cardinality are checked before anything is written
                ReferencedWritePlanner::plan($this, $method, $relation, $documents, withDeletes: false);
            }
        }
    }

    /**
     * The max_targets_per_write limit (opt-in) for the copies an embedded relationship with a target writes: on the
     * distinct targets that receive the copy, when this operation syncs its targets.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $refIds
     *
     * @throws InvalidConfigurationException
     * @throws InvalidRequestException
     */
    private function assertTargetsPerWrite(string $method, array $relation, array $refIds): void
    {
        $type = $relation['type'] ?? null;
        if (! SyncHelper::hasTarget($relation) || (! SyncHelper::is_EO($type) && ! SyncHelper::is_EM($type))) {
            return;
        }
        if (! $this->targetSyncEnabled() || ($this->getOptions()['sync_targets'] ?? true) === false) {
            return;
        }
        SyncLimits::assertTargetsPerWrite(static::class, $method, count($refIds));
    }

    /**
     * The value the local key of a referenced relationship will hold after storeEditAllItems(): the request value
     * when the request writes that item, otherwise the stored one.
     *
     * @param  array<string, mixed>  $relation
     */
    private function nextLocalKeyValue(Request $request, array $relation): mixed
    {
        $localKey = $relation['localKey'] ?? null;
        if (! is_string($localKey)) {
            return null;
        }
        $item = $this->getItems()[$localKey] ?? null;
        if ($item !== null && $request->has($localKey) && SyncHelper::isFillable($item, $this->exists ? 'update' : 'add')) {
            return $request->input($localKey);
        }

        return $this->getAttribute($localKey);
    }

    /**
     * Check, without writing, the full storeWithSync() / updateWithSync() request a parent sends to this model
     * as a referenced child: every item and every top-level relationship key present (an omitted relationship is
     * accepted only with `missing_relationships => keep`, as the child's own write does), and every relationship
     * payload valid (nested referenced relationships included).
     *
     * @throws InvalidRequestException
     * @throws InvalidConfigurationException
     */
    public function assertFullRequestIsValid(Request $request): void
    {
        foreach (array_keys($this->getItems()) as $key) {
            $this->checkRequestExistence($request, $key);
        }
        $this->validateRelationshipRequest($request, false);
    }

    /**
     * @param  bool  $syncTargets
     * @param  array<string, mixed>  $options  'transaction' => true deletes the document and its referenced children in one transaction
     * @return $this
     *
     * @throws MongoAutoSyncException
     */
    public function destroyWithSync($syncTargets = true, array $options = [])
    {
        $deleted = false;
        $this->withTransactionOption($options, function () use ($syncTargets, &$deleted) {
            $deleted = $this->destroyRelationshipsAndDocument((bool) $syncTargets);
        }, (bool) $syncTargets);

        // Dispatch the destroy event (not when a deleting listener cancelled the delete)
        if ($deleted) {
            $this->fireModelEvent('destroyWithSync');
        }

        return $this;
    }

    /**
     * Delete the document; with $syncTargets, its referenced children (onParentDelete) and its copies on the
     * targets go with it. They are deleted once the "deleting" listeners let the delete go on (see
     * fireModelEvent()), while the document still exists (a child scope that requires its parent still finds the
     * children), right before the document itself: a cancelled delete touches nothing.
     *
     * @return bool false when a deleting listener cancelled the delete
     *
     * @throws MongoAutoSyncException
     */
    private function destroyRelationshipsAndDocument(bool $syncTargets): bool
    {
        // Get the relation info
        $relations = $this->getMongoRelation();
        // validated for every relationship before anything is deleted
        $deletesChildren = array_map(fn (array $relation) => SyncHelper::deletesReferencedChildren($relation), $relations);

        if (! $syncTargets) {
            // Delete current object without its children and without background sync of the targets
            return $this->withoutTargetSync(fn () => $this->delete()) !== false;
        }

        foreach ($relations as $method => $relation) {
            $model = $relation['model'] ?? null;
            if ($deletesChildren[$method] && (SyncHelper::is_HM($relation['type']) || SyncHelper::is_HO($relation['type'])) && is_string($model) && is_subclass_of($model, MDModel::class)) {
                // the cascade deletes the children by their _id: a child model keyed otherwise fails here, before
                // another relation's children go (no cascade, no check: the children are not read)
                ReferencedWritePlanner::assertKeyedById($method, new $model);
            }
        }
        // declared nested targets (experimental): validated and budgeted before anything is deleted
        $nested = $this->planNestedTargetRemovals($relations);

        $this->pendingDeleteCascade = function () use ($relations, $deletesChildren) {
            foreach ($relations as $method => $relation) {
                $type = $relation['type'];
                // referenced children follow their onParentDelete policy
                if ((SyncHelper::is_HM($type) || SyncHelper::is_HO($type)) && $deletesChildren[$method]) {
                    $this->deleteReferencedObj($method, $relation);
                }
            }
        };

        try {
            $deleted = $this->delete() !== false;
        } finally {
            $this->pendingDeleteCascade = null;
        }
        if ($deleted) {
            $this->removeFromTargetsAfterDelete($relations);
            foreach ($relations as $method => $relation) {
                // declared nested targets (experimental), planned before the delete
                if (($nested[$method] ?? []) !== []) {
                    $this->deleteNestedTargetCopies($method, $relation, $nested[$method]);
                }
            }
        }

        return $deleted;
    }

    /**
     * The target copies of a deleted document (synchronous path): written once the delete went through, from the
     * stored state, as the background job writes them (SyncTargetJob::syncStoredSource()): a document that no longer
     * exists leaves a deletion of its incarnation on its targets, so a stale writer that read it before the delete
     * cannot add its copy back; a soft-deleted document (still stored, outside its scopes) leaves a removal at its
     * revision. EmbedsOne targets are cleaned only with the clean_embeds_one_targets option (3.x behaviour without).
     *
     * @param  array<string, array<string, mixed>>  $relations
     *
     * @throws MongoAutoSyncException
     */
    private function removeFromTargetsAfterDelete(array $relations): void
    {
        if (! $this->targetSyncEnabled() || config('laravel-mongo-auto-sync.use_background_sync')) {
            return;
        }
        foreach ($relations as $method => $relation) {
            $type = $relation['type'] ?? null;
            $targetIds = SyncHelper::refIds($this->getRawOriginal($method));
            if (! SyncHelper::hasTarget($relation) || ! (SyncHelper::is_EO($type) || SyncHelper::is_EM($type)) || $targetIds === []) {
                continue;
            }
            SyncTargetJob::syncStoredSource(static::class, SyncHelper::storedKey($this), SyncStamp::epochOf($this->getAttributes()[MDModel::SYNC_EPOCH] ?? null), $method, $relation, [], $targetIds, [], [], SyncContext::connectionName($this), self::cleansEmbedsOneTargets());
        }
    }

    /**
     * Whether the synchronous path removes the source from the EmbedsOne targets it stops referencing and when it is
     * deleted, as the background path always does (config clean_embeds_one_targets; default false: the EmbedsOne
     * copy stays, 3.x behaviour).
     */
    private static function cleansEmbedsOneTargets(): bool
    {
        return (bool) config('laravel-mongo-auto-sync.clean_embeds_one_targets', false);
    }

    /**
     * Runs the cascade of a destroyWithSync() once the "deleting" listeners have accepted the delete: after the
     * last listener, before the delete query (also for a model using SoftDeletes).
     *
     * @param  string  $event
     * @param  bool  $halt
     * @return mixed
     */
    protected function fireModelEvent($event, $halt = true)
    {
        $result = parent::fireModelEvent($event, $halt);
        if ($event === 'deleting' && $result !== false && $this->pendingDeleteCascade !== null) {
            $cascade = $this->pendingDeleteCascade;
            $this->pendingDeleteCascade = null;
            $cascade();
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return bool|mixed
     */
    private function getOptionValue(array $options, string $key)
    {
        return Arr::has($options, $key) ? $options[$key] : '';
    }

    /**
     * @param  object  $obj
     * @param  string  $method
     * @param  string  $model
     * @return void
     *
     * @throws InvalidConfigurationException
     */
    public function checkPropertyExistence($obj, string $EOkey, $method = '', $model = '')
    {
        if (! property_exists($obj, $EOkey)) {
            // the object is not part of the message: it is request payload and may hold personal data
            $msg = 'Error - '.$EOkey.' attribute not found in relationship '.($method === '' ? '(unknown)' : "'{$method}'").($model === '' ? '' : ' of '.$model).'.';
            throw new InvalidConfigurationException($msg);
        }
    }

    /**
     * @param  array<string, mixed>  $arr
     * @return void
     *
     * @throws InvalidConfigurationException
     */
    public function checkArrayExistence($arr, string $key)
    {
        if (! Arr::has($arr, $key)) {
            $msg = 'Error - '.$key.' attribute not found in the given array.';
            throw new InvalidConfigurationException($msg);
        }
    }

    /**
     * @return void
     *
     * @throws InvalidRequestException
     */
    private function checkRequestExistence(Request $request, string $key)
    {
        if (! $request->has($key)) {
            $msg = "Error - '{$key}' attribute not found in the request.";
            throw new InvalidRequestException($msg);
        }
    }

    /**
     * @param  bool  $request_has_key
     * @param  bool  $hasTarget
     * @return bool
     */
    public function getIsSkippable($request_has_key, $hasTarget = false)
    {
        return ! $request_has_key && $this->getHasPartialRequest() && ! $hasTarget;
    }

    /**
     * @return bool
     */
    public function getHasPartialRequest()
    {
        return $this->has_partial_request;
    }

    /**
     * Whether a relationship missing from the request keeps its stored value (and only refreshes its targets):
     * always in a partial request, in a full one with the `missing_relationships => keep` config.
     *
     * @throws InvalidConfigurationException
     */
    public function keepsMissingRelationships(): bool
    {
        return $this->getHasPartialRequest() || $this->keepsMissingRelationshipsByConfig();
    }

    /**
     * Whether the `missing_relationships` configuration keeps the relationships a full request omits.
     *
     * @throws InvalidConfigurationException
     */
    private function keepsMissingRelationshipsByConfig(): bool
    {
        $mode = config('laravel-mongo-auto-sync.missing_relationships', 'throw');
        if (! in_array($mode, ['throw', 'keep'], true)) {
            throw new InvalidConfigurationException("Invalid 'missing_relationships' configuration: expected 'throw' or 'keep', got ".SyncHelper::toString($mode).'.');
        }

        return $mode === 'keep';
    }

    /**
     * The embedded documents a request sends, checked before anything is written: their fields (see
     * validateEmbeddedItems()) and the relationships of each document, read from their own keys
     * (`<method>-<nested method>[-<index>]`), recursively.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<object|null>  $documents
     *
     * @throws InvalidRequestException
     */
    private function validateEmbeddedRelationshipKeys(Request $request, string $method, array $relation, array $documents): void
    {
        $type = SyncHelper::toString($relation['type'] ?? null);
        $model = $relation['model'] ?? null;
        $isEO = SyncHelper::is_EO($type);
        if ((! $isEO && ! SyncHelper::is_EM($type)) || ! is_string($model) || ! is_a($model, MDModel::class, true)) {
            return;
        }
        $embedded = new $model;
        $this->validateEmbeddedItems($embedded, $method, $documents);
        $nestedRelations = $embedded->getMongoRelation();

        foreach (array_keys(array_values($documents)) as $i) {
            $counter = SyncHelper::getCounterForRelationships($method, $isEO, ! $isEO, $i);
            foreach ($nestedRelations as $nested => $nestedRelation) {
                $nested = SyncHelper::toString($nested);
                $key = $method.'-'.$nested.$counter;
                // an embedded document is rebuilt from the request, in partial requests too: processing it without
                // the key throws, after the source is written, so the key is required here
                if (! $request->has($key)) {
                    throw new InvalidRequestException("Error - '{$key}' attribute not found in the request.");
                }
                // the documents of a nested relationship are checked like the top-level ones
                $value = $request->input($key);
                SyncHelper::assertSafeRefIds($key, $value);
                $nestedDocuments = $value === null ? [] : SyncHelper::payloadDocuments($key, $value);
                SyncLimits::assertRelationshipItems($key, count($nestedDocuments));
                $this->validateEmbeddedRelationshipKeys($request, $nested, $nestedRelation, $nestedDocuments);
            }
        }
    }

    /**
     * The checks processEmbedOnCurrentCollection() makes on each embedded document, made before anything is
     * written: an update used to clear and save the stored list (and remove the source from its targets) before
     * a missing field or a date that does not parse was found.
     *
     * @param  list<object|null>  $documents
     *
     * @throws InvalidConfigurationException
     * @throws InvalidRequestException
     */
    private function validateEmbeddedItems(MDModel $embedded, string $method, array $documents): void
    {
        $items = $embedded->getItems();
        foreach ($documents as $document) {
            if ($document === null) {
                continue;
            }
            foreach ($items as $key => $item) {
                $key = SyncHelper::toString($key);
                $this->checkPropertyExistence($document, $key, $method, $embedded::class);
                $value = $document->$key;
                if ($key === 'updated_at' || $key === 'created_at' || ! SyncHelper::isMD($item) || $value === '' || $value === null) {
                    continue;
                }
                try {
                    new DateTime(SyncHelper::toString($value));
                } catch (Exception) {
                    throw new InvalidRequestException("Invalid date for '{$key}' in relationship '{$method}': expected a date string.");
                }
            }
        }
    }

    /**
     * Whether a relationship the request omits, and that has no target, is left as stored.
     */
    public function keepsMissingRelationship(bool $hasTarget): bool
    {
        if ($this->getHasPartialRequest()) {
            return ! $hasTarget;
        }

        return ! $hasTarget && $this->keepsMissingRelationships();
    }

    public function setHasPartialRequest(): void
    {
        $this->has_partial_request = $this->getOptionValue(
            $this->getOptions(),
            'request_type'
        ) == 'partial';
    }

    /**
     * @return mixed
     *
     * @throws InvalidRequestException
     */
    private function getRelationshipRequest(string $key, Request $request)
    {
        $this->checkRequestExistence(
            $request,
            $key
        );

        return $request->input($key);
    }

    /**
     * @return Request|null
     */
    public function getRequest()
    {
        return $this->request;
    }

    /**
     * @param  array<string, mixed>  $additionalData
     */
    public function setRequest(Request $request, array $additionalData): void
    {
        $request = $request->merge(self::plainObjectsToArrays($additionalData));
        $this->request = $request;
    }

    /**
     * Symfony's InputBag rejects stdClass values: store them as arrays (same BSON document once saved).
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function plainObjectsToArrays(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value instanceof stdClass) {
                $value = (array) $value;
            }
            if (is_array($value)) {
                $value = self::plainObjectsToArrays($value);
            }
            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * @return Request|null
     */
    public function getPartialGeneratedRequest()
    {
        return $this->partial_generated_request;
    }

    /**
     * @param  array<string, mixed>  $arr
     */
    public function setPartialGeneratedRequest(array $arr): void
    {
        $partial_generated_request = new Request;
        $partial_generated_request->merge($arr);

        $this->partial_generated_request = $partial_generated_request;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions()
    {
        if ($this->options === null) {
            return [];
        }

        return $this->options;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }

    /**
     * @return array<string, mixed>
     */
    public function getTargetAdditionalData()
    {
        if ($this->target_additional_data === null) {
            return [];
        }

        return $this->target_additional_data;
    }

    /**
     * @param  array<string, mixed>  $target_additional_data
     */
    public function setTargetAdditionalData($target_additional_data): void
    {
        $this->target_additional_data = $target_additional_data;
    }

    /**
     * @param  array<string, mixed>  $additionalData
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $target_additional_data
     * @return void
     */
    public function initDataForSync(Request $request, array $additionalData, array $options, array $target_additional_data)
    {
        $this->setRequest($request, $additionalData);
        $this->setTargetAdditionalData($target_additional_data);
        $this->setOptions($options);
        $this->setHasPartialRequest();
    }
}
