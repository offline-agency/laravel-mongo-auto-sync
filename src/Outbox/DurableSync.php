<?php

namespace OfflineAgency\MongoAutoSync\Outbox;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Server;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Exceptions\DurableSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\SyncContextException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;

/**
 * The write side of durable background sync (config durable_sync, docs/4.x/durable-sync.md): instead of pushing a
 * SyncTargetJob to the queue, the package records an outbox intent in the source's database, in the MongoDB
 * transaction that writes the source. `mongo-sync:outbox` (OutboxWorker) applies the intents.
 */
final class DurableSync
{
    /** The source write and its intents are committed together; a standalone server is refused. */
    public const STRICT = 'outbox';

    /** As STRICT on a replica set; on a standalone server the intent is written right after the source. */
    public const BEST_EFFORT = 'outbox_best_effort';

    /**
     * Replaces the topology check (fn (ConnectionInterface): bool, true = transactions are available).
     *
     * @internal for the package's tests only
     */
    public static ?Closure $transactionSupport = null;

    /**
     * @throws InvalidConfigurationException
     */
    public static function mode(): ?string
    {
        $mode = config('laravel-mongo-auto-sync.durable_sync');
        if ($mode === null || $mode === false || $mode === '') {
            return null;
        }
        if ($mode !== self::STRICT && $mode !== self::BEST_EFFORT) {
            throw new InvalidConfigurationException("The durable_sync option must be false, '".self::STRICT."' or '".self::BEST_EFFORT."'.");
        }

        return $mode;
    }

    /**
     * Whether background sync goes through the outbox (durable_sync set and use_background_sync on).
     *
     * @throws InvalidConfigurationException
     */
    public static function active(): bool
    {
        return (bool) config('laravel-mongo-auto-sync.use_background_sync') && self::mode() !== null;
    }

    /**
     * Whether a write of $model must run in a MongoDB transaction so that the intents it records are committed
     * with it: false when no intent is due (durable sync off, target sync disabled for the instance, no relation
     * with a target) and, in best-effort mode, on a standalone server.
     *
     * @throws DurableSyncException strict mode on a server without transactions: nothing has been written
     * @throws InvalidConfigurationException
     */
    public static function requiresTransaction(MDModel $model): bool
    {
        if (! self::active() || ! $model->targetSyncEnabled() || ! self::hasBackgroundTargets($model)) {
            return false;
        }
        if (self::supportsTransactions($model->getConnection())) {
            return true;
        }
        if (self::mode() === self::STRICT) {
            throw new DurableSyncException("durable_sync 'outbox' needs MongoDB transactions (a replica set or a sharded cluster): ".$model::class.' was not written. Use a replica set, or set durable_sync to \''.self::BEST_EFFORT.'\' to accept a non-atomic intent on a standalone server.');
        }

        return false;
    }

    /**
     * Whether the server behind $connection runs transactions (anything but a standalone server). Read from the
     * driver's topology: no command is sent.
     */
    public static function supportsTransactions(ConnectionInterface $connection): bool
    {
        if (self::$transactionSupport !== null) {
            return (bool) (self::$transactionSupport)($connection);
        }

        return $connection instanceof MongoConnection
            && $connection->getClient()?->getManager()->selectServer()->getType() !== Server::TYPE_STANDALONE;
    }

    /**
     * Owe the target sync of one relation of $source: an outbox intent when durable sync is active, otherwise the
     * SyncTargetJob pushed to the queue as before.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     * @param  'save'|'delete'|'repair'  $operation
     *
     * @throws InvalidConfigurationException
     * @throws SyncContextException
     */
    public static function dispatchFor(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds, string $operation): void
    {
        if (! self::active()) {
            SyncTargetJob::dispatchFor($source, $method, $relation, $currentTargetIds, $removedTargetIds);

            return;
        }

        self::record($source, $method, $relation, $currentTargetIds, $removedTargetIds, $operation);
    }

    /**
     * Insert the outbox intent of one relation of $source, in the open transaction of its connection when there
     * is one. The intent holds the same SyncTargetJob the queue would get (ids, relation keys, context, the
     * target_additional_data of the relation's mini model), serialised as a queue payload is.
     *
     * The idempotency key (the _id) is the SHA-256 of the context (connection, database, tenant), the source class
     * and stored id, the relation, the operation, the source revision (MDModel::SYNC_REVISION when the source has
     * one) and the change id generated for this record: replaying the same insert ($setOnInsert upsert) never
     * creates a second intent.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $currentTargetIds
     * @param  list<int|string>  $removedTargetIds
     * @return string the idempotency key
     *
     * @throws InvalidConfigurationException
     * @throws SyncContextException
     */
    public static function record(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds, string $operation): string
    {
        $connection = $source->getConnection();
        if (! $connection instanceof MongoConnection) {
            throw new InvalidConfigurationException('Durable sync needs a MongoDB connection, '.$source::class.' uses '.$connection->getName().'.');
        }

        $job = SyncTargetJob::make($source, $method, $relation, $currentTargetIds, $removedTargetIds);
        $context = SyncContext::fromArray($job->context ?? [])->toArray();
        $revision = $source->getAttributes()[MDModel::SYNC_REVISION] ?? null;
        $revision = is_int($revision) ? $revision : null;
        $change = (string) new ObjectId;
        $key = hash('sha256', json_encode([
            $context['connection'], $context['database'], $context['tenant'], $job->sourceClass, $job->sourceId, $method, $operation, $revision, $change,
        ], JSON_THROW_ON_ERROR));
        $now = new UTCDateTime(Date::now());

        $session = $connection->getSession();
        $connection->getCollection(self::collection())->updateOne(['_id' => $key], ['$setOnInsert' => [
            'context' => $context,
            'source_class' => $job->sourceClass,
            'source_id' => $job->sourceId,
            'method' => $method,
            'operation' => $operation,
            'revision' => $revision,
            'change_id' => $change,
            'current_ids' => $job->currentTargetIds,
            'removed_ids' => $job->removedTargetIds,
            'job' => serialize($job),
            'status' => OutboxWorker::PENDING,
            'attempts' => 0,
            'next_attempt_at' => $now,
            'lease_owner' => null,
            'lease_expires_at' => null,
            'last_error' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'expire_at' => null,
        ]], ['upsert' => true] + ($session?->isInTransaction() === true ? ['session' => $session] : []));

        return $key;
    }

    /**
     * The name of the outbox collection (outbox.collection, default mongo_sync_outbox; the connection's prefix
     * applies).
     */
    public static function collection(): string
    {
        $collection = config('laravel-mongo-auto-sync.outbox.collection');

        return is_string($collection) && $collection !== '' ? $collection : 'mongo_sync_outbox';
    }

    /**
     * Whether $model has an embedded relation whose target background sync writes (as the observer selects them).
     */
    private static function hasBackgroundTargets(MDModel $model): bool
    {
        foreach ($model->getMongoRelation() as $relation) {
            $type = $relation['type'] ?? null;
            if (SyncHelper::hasTarget($relation) && (SyncHelper::is_EO($type) || SyncHelper::is_EM($type))) {
                return true;
            }
        }

        return false;
    }
}
