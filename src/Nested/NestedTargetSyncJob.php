<?php

namespace OfflineAgency\MongoAutoSync\Nested;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Arr;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Observers\MongoAutoSyncObserver;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;

/**
 * Background sync of the declared nested targets of one relation (experimental), dispatched next to SyncTargetJob
 * for a relation that declares nestedTargets. It carries ids only: the relation configuration is read from the
 * source class when the job runs (so its paths are validated then), and the source is reloaded, as SyncTargetJob
 * does: the targets the stored source still references get their nested copies refreshed, the others lose them.
 * The mini model is built from the stored source (target_additional_data is not applied on this path).
 *
 * @internal
 */
final class NestedTargetSyncJob implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @var array<string, mixed>|null SyncContext::toArray() of the source when the job was dispatched
     */
    public ?array $context = null;

    /**
     * @param  class-string<MDModel>  $sourceClass
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     */
    public function __construct(
        public readonly string $sourceClass,
        public readonly int|string $sourceId,
        public readonly string $method,
        public readonly array $currentTargetIds,
        public readonly array $removedTargetIds,
        ?SyncContext $context = null,
    ) {
        $this->context = $context?->toArray();
    }

    /**
     * Queue the job when $relation declares nested targets (nothing otherwise).
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     */
    public static function dispatchFor(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds): void
    {
        if (! array_key_exists('nestedTargets', $relation)) {
            return;
        }
        $job = new self($source::class, SyncHelper::storedKey($source), $method, array_values($currentTargetIds), array_values($removedTargetIds), SyncContext::capture($source));
        $connection = config('laravel-mongo-auto-sync.queue_connection');
        if (is_string($connection) && $connection !== '') {
            $job->onConnection($connection);
        }
        $queue = config('laravel-mongo-auto-sync.queue_name');
        if (is_string($queue) && $queue !== '') {
            $job->onQueue($queue);
        }
        dispatch($job);
    }

    /**
     * @throws MongoAutoSyncException
     */
    public function handle(): void
    {
        $context = $this->context === null ? null : SyncContext::fromArray($this->context);
        $sync = fn () => MongoAutoSyncObserver::withoutDispatching(fn () => $this->sync($context));
        $context === null ? $sync() : $context->run($sync);
    }

    /**
     * @throws MongoAutoSyncException
     */
    private function sync(?SyncContext $context): void
    {
        $sourceModel = new $this->sourceClass;
        $relation = $sourceModel->getMongoRelation()[$this->method] ?? [];
        $paths = NestedTargets::paths($this->sourceClass, $this->method, $relation);
        if ($paths === []) {
            return;
        }
        $sourceConnection = $context === null ? SyncContext::connectionName($sourceModel) : $context->connection;
        // @phpstan-ignore argument.type (laravel-mongodb's whereRaw() accepts a filter array)
        $source = $sourceModel->setConnection($sourceConnection)->newQuery()->whereRaw(SyncHelper::exactIdFilter(SyncHelper::idVariants($this->sourceId)))->first();
        $source = $source instanceof MDModel ? $source : null;

        // the stored source decides, as in SyncTargetJob: a stale job never re-adds a reference removed meanwhile
        $stillReferenced = $source === null ? [] : SyncHelper::refIds(Arr::get($source->getAttributes(), $this->method));
        $upsertIds = SyncHelper::intersectIds($this->currentTargetIds, $stillReferenced);
        $removeIds = SyncHelper::diffIds(SyncHelper::uniqueIds([...$this->currentTargetIds, ...$this->removedTargetIds]), $stillReferenced);
        NestedTargets::assertBudget($this->sourceClass, $this->method, $paths, [...$upsertIds, ...$removeIds]);

        $targetModel = SyncContext::targetModel($this->sourceClass, $sourceConnection, SyncHelper::toString($relation['modelTarget']));
        NestedTargets::remove($targetModel, TargetWriter::find($targetModel, $removeIds), $paths, $this->sourceId);
        if ($source === null || $upsertIds === []) {
            return;
        }
        $source->setRequest(new Request, []);
        $source->setMiniModels();
        NestedTargets::refresh($targetModel, TargetWriter::find($targetModel, $upsertIds), $paths, $this->sourceId, $source->getEmbedModel(SyncHelper::toString($relation['modelOnTarget']))->getAttributes());
    }
}
