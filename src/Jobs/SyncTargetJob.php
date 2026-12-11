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
use OfflineAgency\MongoAutoSync\Exceptions\SyncContextException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Observers\MongoAutoSyncObserver;

/**
 * Keeps the mini model of a source document in sync on the target documents of one relation.
 *
 * The payload carries ids only (no SerializesModels): the source is reloaded when the job runs, so the job
 * reflects the latest stored state and can run more than once with the same result. Two jobs of the same source
 * running at the same time can still leave the older mini model on a target, and the target_additional_data a
 * job carries is the one of its own request (see "Known issues" in CHANGELOG.md).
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
     * Payload version: 2 carries the database context. Jobs queued by the 4.0 pre-releases unserialize with the
     * default 1 (no context).
     */
    public int $payloadVersion = 1;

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
    ) {
        $this->payloadVersion = 2;
        $this->context = $context?->toArray();
    }

    /**
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     */
    public static function dispatchFor(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds): PendingDispatch
    {
        $job = new self(
            $source::class,
            SyncHelper::storedKey($source),
            $method,
            $relation,
            array_values($currentTargetIds),
            array_values($removedTargetIds),
            [], // the mini model is rebuilt from the stored source: no request input (and no secrets) in the payload
            $source->getTargetAdditionalData(),
            SyncContext::capture($source),
        );

        $connection = config('laravel-mongo-auto-sync.queue_connection');
        if (is_string($connection) && $connection !== '') {
            $job->onConnection($connection);
        }

        $queue = config('laravel-mongo-auto-sync.queue_name');
        if (is_string($queue) && $queue !== '') {
            $job->onQueue($queue);
        }

        return new PendingDispatch($job);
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
        /** @var class-string<MDModel> $modelTarget */
        $modelTarget = $this->relation['modelTarget'];
        $methodOnTarget = SyncHelper::toString($this->relation['methodOnTarget']);
        $modelOnTarget = SyncHelper::toString($this->relation['modelOnTarget']);
        $typeOnTarget = Arr::get($this->relation, 'typeOnTarget', 'EmbedsMany');
        $is_EO_target = SyncHelper::is_EO($typeOnTarget);
        $is_EM_target = SyncHelper::is_EM($typeOnTarget);

        $sourceConnection = $context === null ? SyncContext::connectionName(new $this->sourceClass) : $context->connection;

        // the source by its key with its type (find() would cast an integer key to the model's key type)
        // @phpstan-ignore argument.type (laravel-mongodb's whereRaw() accepts a filter array)
        $source = (new $this->sourceClass)->setConnection($sourceConnection)->newQuery()->whereRaw(['_id' => ['$in' => SyncHelper::idVariants($this->sourceId)]])->first();
        $source = $source instanceof MDModel ? $source : null;

        // Trust the stored source over the payload: a stale job must not re-add a reference removed meanwhile.
        $stillReferenced = $source === null ? [] : SyncHelper::refIds(Arr::get($source->getAttributes(), $this->method));
        $upsertIds = SyncHelper::intersectIds($this->currentTargetIds, $stillReferenced);
        $removeIds = SyncHelper::diffIds(SyncHelper::uniqueIds([...$this->currentTargetIds, ...$this->removedTargetIds]), $stillReferenced);

        if ($upsertIds === [] && $removeIds === []) {
            return;
        }

        // the targets by their ids with both stored forms, as the synchronous path finds them
        $targets = SyncHelper::whereIdIn(SyncContext::targetModel($this->sourceClass, $sourceConnection, $modelTarget)->newQuery(), [...$upsertIds, ...$removeIds])
            ->get()
            ->keyBy(fn (MDModel $target) => SyncHelper::idKey(SyncHelper::storedKey($target)));

        // 1. removals first
        foreach ($removeIds as $id) {
            $target = $targets->get(SyncHelper::idKey($id));
            if ($target instanceof MDModel) {
                $target->removeRelationWithSync($methodOnTarget, $this->sourceId, $is_EO_target, $is_EM_target);
            }
        }

        if ($source === null || $upsertIds === []) {
            return;
        }

        // 2. upserts with the mini model built from the stored source, as the synchronous path does
        $request = new Request;
        $request->merge($this->requestData);
        $source->setRequest($request, []);
        $source->setTargetAdditionalData($this->targetAdditionalData);
        $source->setMiniModels();
        $miniModel = $source->getEmbedModel($modelOnTarget);

        foreach ($upsertIds as $id) {
            $target = $targets->get(SyncHelper::idKey($id));
            if ($target instanceof MDModel) {
                $target->updateRelationWithSync($miniModel, $methodOnTarget, $is_EO_target, $is_EM_target);
            }
        }

        // TODO: nested sync (targets of level > 1) is not performed on the background path.
    }
}
