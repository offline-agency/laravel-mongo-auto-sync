<?php

namespace OfflineAgency\MongoAutoSync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Arr;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\SyncContextException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Helpers\SyncLimits;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Observers\MongoAutoSyncObserver;
use OfflineAgency\MongoAutoSync\Relationships\SyncStamp;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;

/**
 * Keeps the mini model of a source document in sync on the target documents of one relation.
 *
 * The payload carries ids only (no SerializesModels): the source is reloaded when the job runs, so the job
 * reflects the latest stored state and can run more than once with the same result. Besides the ids it carries the
 * keys of the relation configuration it reads (modelTarget, methodOnTarget, modelOnTarget, typeOnTarget), the
 * database context, and the application data that builds the mini model: the target_additional_data values given
 * for the items of the relation's modelOnTarget (nothing else of the request). The target_additional_data a job
 * carries is the one of its own request (see "Known issues" in CHANGELOG.md).
 *
 * Stale writes: the job writes the copies of the state it read, stamped with the revision of that state
 * (MDModel::SYNC_REVISION) and the incarnation of the source (MDModel::SYNC_EPOCH); a target that already holds the
 * copy, or the tombstone of a removal, of a newer state keeps it (TargetWriter, docs/4.x/concurrency.md). Reordered,
 * duplicate, retried and delayed jobs therefore converge on the latest state of the source.
 *
 * Dispatched inside a database transaction, the job is queued when the transaction commits and dropped when it
 * rolls back (ShouldQueueAfterCommit). laravel-mongodb does not report a transaction() whose callback failed to
 * Laravel: a job registered in it runs at the next commit on the connection. The 'transaction' option of
 * storeWithSync() / updateWithSync() rolls such a transaction back itself; in a transaction of the caller the
 * job runs, and as it reloads the stored source it leaves the targets as the rolled-back write found them.
 */
final class SyncTargetJob implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Payload version: 2 carries the database context, 3 the incarnation of the source. Jobs queued by the 4.0
     * pre-releases unserialize with the default 1 (no context), jobs queued by 4.0 / 4.1 with 2 (no incarnation).
     */
    public int $payloadVersion = 1;

    /**
     * MDModel::SYNC_EPOCH of the source when the job was dispatched (null: a source written before 4.2, or a job
     * queued by 4.1): the incarnation a deletion is recorded for when the job no longer finds the source.
     */
    public ?string $sourceEpoch = null;

    /**
     * Attempts to read a consistent state of a source that changes between the reads (see readSource()).
     */
    private const READ_ATTEMPTS = 5;

    /**
     * SyncContext::toArray() of the source when the job was dispatched; null = the models' own connections.
     *
     * @var array<string, mixed>|null
     */
    public ?array $context = null;

    /**
     * @param  class-string<MDModel>  $sourceClass
     * @param  array<string, mixed>  $relation  one entry of getMongoRelation()
     * @param  int|string  $sourceId  the key of the source as stored (an integer stays an integer)
     * @param  list<int|string>  $currentTargetIds  targets that must contain the source mini model (upsert)
     * @param  list<int|string>  $removedTargetIds  targets that must no longer contain it
     * @param  array<string, mixed>  $requestData  values preferred over the stored source when building the mini model (empty for jobs dispatched by the package)
     * @param  array<string, mixed>  $targetAdditionalData
     */
    public function __construct(
        public readonly string $sourceClass,
        public readonly int|string $sourceId,
        public readonly string $method,
        public readonly array $relation,
        public readonly array $currentTargetIds,
        public readonly array $removedTargetIds = [],
        public readonly array $requestData = [],
        public readonly array $targetAdditionalData = [],
        ?SyncContext $context = null,
        ?string $sourceEpoch = null,
    ) {
        $this->payloadVersion = 3;
        $this->context = $context?->toArray();
        $this->sourceEpoch = $sourceEpoch;
    }

    /**
     * The keys of the relation configuration the job reads: the rest of the configuration is not serialised.
     */
    private const RELATION_KEYS = ['modelTarget', 'methodOnTarget', 'modelOnTarget', 'typeOnTarget'];

    /**
     * The part of the target_additional_data of the request that builds the mini model of this relation: the values
     * given for the items of $modelOnTarget (`[$modelOnTarget => [item => value]]`), nothing else of the
     * application's data.
     *
     * @param  array<string, mixed>  $targetAdditionalData
     * @return array<string, mixed>
     */
    private static function miniModelData(array $targetAdditionalData, string $modelOnTarget): array
    {
        if ($targetAdditionalData === [] || ! is_a($modelOnTarget, MDModel::class, true)) {
            return [];
        }
        $data = [];
        foreach (array_keys((new $modelOnTarget)->getItems()) as $key) {
            // the ref_id of a mini model is read from the source's _id (ModelAdditionalMethod::getObjValueToBeSaved())
            $path = $modelOnTarget.'.'.($key === 'ref_id' ? '_id' : $key);
            if (Arr::has($targetAdditionalData, $path)) {
                Arr::set($data, $path, Arr::get($targetAdditionalData, $path));
            }
        }

        return SyncHelper::attributes($data);
    }

    /**
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     */
    public static function dispatchFor(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds): PendingDispatch
    {
        return new PendingDispatch(self::make($source, $method, $relation, $currentTargetIds, $removedTargetIds));
    }

    /**
     * The job dispatchFor() pushes, without pushing it (durable sync stores it in an outbox intent).
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     */
    public static function make(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds): self
    {
        $relation = array_intersect_key($relation, array_flip(self::RELATION_KEYS));
        $job = new self(
            $source::class,
            SyncHelper::storedKey($source),
            $method,
            $relation,
            array_values($currentTargetIds),
            array_values($removedTargetIds),
            [], // the mini model is rebuilt from the stored source: no request input (and no secrets) in the payload
            self::miniModelData($source->getTargetAdditionalData(), SyncHelper::toString($relation['modelOnTarget'] ?? null)),
            SyncContext::capture($source),
            SyncStamp::epochOf($source->getAttributes()[MDModel::SYNC_EPOCH] ?? null),
        );

        $connection = config('laravel-mongo-auto-sync.queue_connection');
        if (is_string($connection) && $connection !== '') {
            $job->onConnection($connection);
        }

        $queue = config('laravel-mongo-auto-sync.queue_name');
        if (is_string($queue) && $queue !== '') {
            $job->onQueue($queue);
        }

        return $job;
    }

    /**
     * @throws SyncContextException
     */
    public function handle(): void
    {
        if ($this->payloadVersion < 2 && SyncContext::resolver() !== null) {
            throw new SyncContextException('The job was queued without a database context while a context_resolver is configured: drain the queue with the previous release before upgrading.');
        }

        $sync = fn () => MongoAutoSyncObserver::withoutDispatching(fn () => $this->sync($this->context === null ? null : SyncContext::fromArray($this->context)));
        $this->context === null ? $sync() : SyncContext::fromArray($this->context)->run($sync);
    }

    private function sync(?SyncContext $context): void
    {
        $sourceConnection = $context === null ? SyncContext::connectionName(new $this->sourceClass) : $context->connection;

        self::syncStoredSource($this->sourceClass, $this->sourceId, $this->sourceEpoch, $this->method, $this->relation, $this->currentTargetIds, $this->removedTargetIds, $this->requestData, $this->targetAdditionalData, $sourceConnection);
    }

    /**
     * Write on the targets of one relation the copies of the stored state of a source: the background job, and the
     * synchronous path when another write of the source came between its save and its target writes, or after a
     * destroyWithSync(). The source is read once (readSource()); the targets it still references among
     * $currentTargetIds get its mini model, the others of $currentTargetIds and $removedTargetIds lose it, each write
     * stamped with the revision of the state read (TargetWriter, SyncStamp). $cleansEmbedsOne false: an EmbedsOne
     * target is never cleaned (the synchronous path without the clean_embeds_one_targets option).
     *
     * @internal
     *
     * @param  class-string<MDModel>  $sourceClass
     * @param  array<string, mixed>  $relation  modelTarget, methodOnTarget, modelOnTarget, typeOnTarget
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $targetAdditionalData
     *
     * @throws MongoAutoSyncException
     */
    public static function syncStoredSource(string $sourceClass, int|string $sourceId, ?string $sourceEpoch, string $method, array $relation, array $currentTargetIds, array $removedTargetIds, array $requestData, array $targetAdditionalData, string $sourceConnection, bool $cleansEmbedsOne = true): void
    {
        /** @var class-string<MDModel> $modelTarget */
        $modelTarget = $relation['modelTarget'];
        $methodOnTarget = SyncHelper::toString($relation['methodOnTarget']);
        $modelOnTarget = SyncHelper::toString($relation['modelOnTarget']);
        $typeOnTarget = Arr::get($relation, 'typeOnTarget', 'EmbedsMany');
        $is_EO_target = SyncHelper::is_EO($typeOnTarget);
        $is_EM_target = SyncHelper::is_EM($typeOnTarget);

        [$source, $stamp] = self::readSource($sourceClass, $sourceConnection, $sourceId, $sourceEpoch);
        if ($stamp === null) {
            return; // the source changed at every read: each of those writes syncs its own state
        }

        // Trust the stored source over the payload: a stale job must not re-add a reference removed meanwhile.
        $stillReferenced = $source === null ? [] : SyncHelper::refIds(Arr::get($source->getAttributes(), $method));
        $upsertIds = SyncHelper::intersectIds($currentTargetIds, $stillReferenced);
        $removeIds = $is_EO_target && ! $cleansEmbedsOne ? [] : SyncHelper::diffIds(SyncHelper::uniqueIds([...$currentTargetIds, ...$removedTargetIds]), $stillReferenced);

        if ($upsertIds === [] && $removeIds === []) {
            return;
        }

        // the targets as the synchronous path finds them (TargetWriter::find()): one read, then one update for the
        // removals and one for the upserts, each filtered by the stored _id of the selected targets
        $targetModel = SyncContext::targetModel($sourceClass, $sourceConnection, $modelTarget);
        SyncLimits::assertJobWithinLimits($sourceClass, $sourceId, $method, $relation, $requestData, $targetAdditionalData, $source, $targetModel, $upsertIds); // opt-in limits, before any write
        $targets = TargetWriter::find($targetModel, [...$upsertIds, ...$removeIds]);

        // 1. removals first: a tombstone of the state read (a deletion when the source is gone)
        $removal = $stamp->state === SyncStamp::PRESENT ? new SyncStamp($stamp->revision, $stamp->epoch, SyncStamp::REMOVED) : $stamp;
        TargetWriter::remove($targetModel, self::pick($targets, $removeIds), $methodOnTarget, $sourceId, $is_EO_target, $is_EM_target, $removal);

        $upsertTargets = self::pick($targets, $upsertIds);
        if ($source === null || $upsertTargets === []) {
            return;
        }

        // 2. upserts with the mini model built from the stored source, as the synchronous path does
        $request = new Request;
        $request->merge($requestData);
        $source->setRequest($request, []);
        $source->setTargetAdditionalData($targetAdditionalData);
        $source->setMiniModels();

        TargetWriter::upsert($targetModel, $upsertTargets, $methodOnTarget, $source->getEmbedModel($modelOnTarget)->getAttributes(), $is_EM_target, $stamp);

        // TODO: nested sync (targets of level > 1) is not performed on the background path.
    }

    /**
     * The stored source with the stamp of the state read, by its key with its type (find() would cast an integer key
     * to the model's key type), compared exactly (a case-insensitive default collation of the source collection
     * would also match "ALPHA" for "alpha"):
     * - read through the model's query (global scopes, soft deletes): the source and the stamp of that state;
     * - not there, but stored outside the scopes (soft deleted...): no source, and a removal at the revision of the
     *   stored document, once a second read confirms that the document at that revision is outside the scopes;
     * - not stored: no source, and a deletion of the incarnation $sourceEpoch;
     * - a source that changes between the reads every time: [null, null] (nothing to write, every one of those
     *   writes syncs its own state).
     *
     * @param  class-string<MDModel>  $sourceClass
     * @return array{0: MDModel|null, 1: SyncStamp|null}
     */
    private static function readSource(string $sourceClass, string $sourceConnection, int|string $sourceId, ?string $sourceEpoch): array
    {
        $model = (new $sourceClass)->setConnection($sourceConnection);
        $exact = SyncHelper::exactIdFilter(SyncHelper::idVariants($sourceId));

        // @phpstan-ignore argument.type (laravel-mongodb's whereRaw() accepts a filter array)
        $source = $model->newQuery()->whereRaw($exact)->first();
        for ($attempt = 1; ! $source instanceof MDModel && $attempt <= self::READ_ATTEMPTS; $attempt++) {
            // @phpstan-ignore argument.type
            $stored = $model->newQueryWithoutScopes()->whereRaw($exact)->first();
            if (! $stored instanceof MDModel) {
                return [null, new SyncStamp(0, $sourceEpoch, SyncStamp::DELETED)];
            }
            $revision = $stored->getAttributes()[MDModel::SYNC_REVISION] ?? null;
            $atRevision = $exact + [MDModel::SYNC_REVISION => is_int($revision) ? $revision : null];
            // @phpstan-ignore argument.type
            $source = $model->newQuery()->whereRaw($atRevision)->first();
            // @phpstan-ignore argument.type
            if (! $source instanceof MDModel && $model->newQueryWithoutScopes()->whereRaw($atRevision)->exists()) {
                // the same revision, so the same state, before and after the scoped read: outside the scopes
                return [null, SyncStamp::of($stored->getAttributes(), SyncStamp::REMOVED)];
            }
        }

        return $source instanceof MDModel ? [$source, SyncStamp::of($source->getAttributes())] : [null, null];
    }

    /**
     * @param  array<string, MDModel>  $targets  by SyncHelper::idKey()
     * @param  list<int|string>  $ids
     * @return list<MDModel>
     */
    private static function pick(array $targets, array $ids): array
    {
        $picked = [];
        foreach ($ids as $id) {
            if (isset($targets[SyncHelper::idKey($id)])) {
                $picked[] = $targets[SyncHelper::idKey($id)];
            }
        }

        return $picked;
    }
}
