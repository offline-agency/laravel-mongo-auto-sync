<?php

namespace OfflineAgency\MongoAutoSync\Outbox;

use DateTimeInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Laravel\Connection as MongoConnection;
use MongoDB\Operation\FindOneAndUpdate;
use OfflineAgency\MongoAutoSync\Exceptions\DurableSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Throwable;

/**
 * Applies the outbox intents of one connection (and tenant) at least once: an intent is claimed atomically with a
 * lease (findOneAndUpdate), its SyncTargetJob is run in this process, and it is acknowledged ("done") only by the
 * owner of a lease that has not been taken over. A failure is retried with exponential backoff and, after
 * outbox.max_attempts attempts, the intent becomes a dead letter. Several workers can run at the same time: a
 * leased intent is invisible to the others until its lease expires; an intent can then run twice, which the job
 * tolerates (it reloads the stored source).
 *
 * Use it inside the tenant (SyncContextResolver::run()) for tenant databases: it only reads the intents recorded
 * with this connection name, the database the connection points to now, and $tenant.
 */
final class OutboxWorker
{
    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const DONE = 'done';

    public const DEAD = 'dead';

    public readonly string $owner;

    public function __construct(
        private readonly string $connectionName,
        private readonly ?string $tenant = null,
        ?string $owner = null,
    ) {
        $this->owner = $owner ?? sprintf('%s:%d:%s', gethostname(), getmypid(), bin2hex(random_bytes(6)));
    }

    /**
     * Claim, apply and acknowledge up to $limit intents, one at a time.
     *
     * @return array{done: int, retried: int, dead: int, stale: int}
     *
     * @throws InvalidConfigurationException
     */
    public function process(int $limit, int $leaseSeconds): array
    {
        $stats = ['done' => 0, 'retried' => 0, 'dead' => 0, 'stale' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $intent = $this->claim($leaseSeconds);
            if ($intent === null) {
                break;
            }
            if (self::int($intent['attempts'] ?? 0) > self::maxAttempts()) {
                // its previous lease expired max_attempts times without an acknowledgement (a worker crashing on it)
                $stats[$this->fail($intent, new DurableSyncException('The intent was claimed more than max_attempts times without being acknowledged.'))]++;

                continue;
            }
            try {
                $this->apply($intent);
            } catch (Throwable $e) {
                $stats[$this->fail($intent, $e)]++;

                continue;
            }
            $stats[$this->ack($intent) ? 'done' : 'stale']++;
        }

        return $stats;
    }

    /**
     * Atomically take the oldest due intent (pending and due, or processing with an expired lease) and lease it to
     * this worker for $leaseSeconds; its attempts are incremented.
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidConfigurationException
     */
    public function claim(int $leaseSeconds): ?array
    {
        $now = Date::now();
        $intent = $this->collection()->findOneAndUpdate(
            $this->scope() + ['$or' => [
                ['status' => self::PENDING, 'next_attempt_at' => ['$lte' => self::date($now)]],
                ['status' => self::PROCESSING, 'lease_expires_at' => ['$lte' => self::date($now)]],
            ]],
            [
                '$set' => [
                    'status' => self::PROCESSING,
                    'lease_owner' => $this->owner,
                    'lease_expires_at' => self::date($now->copy()->addSeconds($leaseSeconds)),
                    'updated_at' => self::date($now),
                ],
                '$inc' => ['attempts' => 1],
            ],
            ['sort' => ['next_attempt_at' => 1, 'change_id' => 1], 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER, 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
        );

        /** @var array<string, mixed>|null $intent */
        return $intent;
    }

    /**
     * Run the SyncTargetJob of $intent in this process (the job re-reads the stored source and writes the targets).
     *
     * @param  array<string, mixed>  $intent
     *
     * @throws DurableSyncException when the stored job cannot be read
     */
    public function apply(array $intent): void
    {
        $payload = $intent['job'] ?? null;
        $job = is_string($payload) ? unserialize($payload) : null;
        if (! $job instanceof SyncTargetJob) {
            throw new DurableSyncException('The intent does not hold a SyncTargetJob.');
        }

        $job->handle();
    }

    /**
     * Mark $intent done, if this worker still holds its lease (false: the lease expired and another worker took
     * the intent over, which applies and acknowledges it).
     *
     * @param  array<string, mixed>  $intent
     *
     * @throws InvalidConfigurationException
     */
    public function ack(array $intent): bool
    {
        $now = Date::now();

        return $this->collection()->updateOne($this->leased($intent), ['$set' => [
            'status' => self::DONE,
            'lease_owner' => null,
            'lease_expires_at' => null,
            'updated_at' => self::date($now),
            'done_at' => self::date($now),
            'expire_at' => self::date($now->copy()->addDays(self::config('retention_days', 7, 0))),
        ]])->getMatchedCount() === 1;
    }

    /**
     * Record the failure of $intent (if this worker still holds its lease): retried after a backoff, or a dead
     * letter once its attempts reach outbox.max_attempts. Only the exception class and code are stored: messages
     * can quote the application's values.
     *
     * @param  array<string, mixed>  $intent
     * @return 'retried'|'dead'|'stale'
     *
     * @throws InvalidConfigurationException
     */
    public function fail(array $intent, Throwable $exception): string
    {
        $now = Date::now();
        $attempts = self::int($intent['attempts'] ?? 0);
        $dead = $attempts >= self::maxAttempts();
        $backoff = min(self::config('backoff_seconds', 10, 0) * 2 ** max(0, $attempts - 1), self::config('max_backoff_seconds', 3600, 0));
        $matched = $this->collection()->updateOne($this->leased($intent), ['$set' => [
            'status' => $dead ? self::DEAD : self::PENDING,
            'lease_owner' => null,
            'lease_expires_at' => null,
            'next_attempt_at' => self::date($now->copy()->addSeconds($backoff)),
            'updated_at' => self::date($now),
            'last_error' => ['class' => $exception::class, 'code' => $exception->getCode(), 'at' => self::date($now)],
        ]])->getMatchedCount();

        return $matched !== 1 ? 'stale' : ($dead ? 'dead' : 'retried');
    }

    /**
     * Delete the intents applied more than outbox.retention_days ago. Dead letters are kept.
     *
     * @throws InvalidConfigurationException
     */
    public function prune(): int
    {
        return (int) $this->collection()->deleteMany($this->scope() + [
            'status' => self::DONE,
            'expire_at' => ['$lte' => self::date(Date::now())],
        ])->getDeletedCount();
    }

    /**
     * Give the dead letters a new round of attempts, due now.
     *
     * @throws InvalidConfigurationException
     */
    public function requeueDead(): int
    {
        $now = self::date(Date::now());

        return (int) $this->collection()->updateMany($this->scope() + ['status' => self::DEAD], ['$set' => [
            'status' => self::PENDING,
            'attempts' => 0,
            'next_attempt_at' => $now,
            'updated_at' => $now,
        ]])->getModifiedCount();
    }

    /**
     * Create the indexes the worker's queries use (idempotent: an existing index with the same keys and name is
     * kept).
     *
     * @return list<string> the index names
     *
     * @throws InvalidConfigurationException
     */
    public function setup(): array
    {
        $context = ['context.connection' => 1, 'context.database' => 1, 'context.tenant' => 1, 'status' => 1];

        /** @var list<string> */
        return $this->collection()->createIndexes([
            ['key' => $context + ['next_attempt_at' => 1], 'name' => 'mongo_sync_outbox_due'],
            ['key' => $context + ['lease_expires_at' => 1], 'name' => 'mongo_sync_outbox_lease'],
            ['key' => $context + ['expire_at' => 1], 'name' => 'mongo_sync_outbox_retention'],
        ]);
    }

    /**
     * @return array{'context.connection': string, 'context.database': string, 'context.tenant': string|null}
     *
     * @throws InvalidConfigurationException
     */
    private function scope(): array
    {
        return [
            'context.connection' => $this->connectionName,
            'context.database' => $this->connection()->getDatabaseName(),
            'context.tenant' => $this->tenant,
        ];
    }

    /**
     * The filter of a write made under this worker's lease on $intent.
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function leased(array $intent): array
    {
        return ['_id' => $intent['_id'] ?? null, 'status' => self::PROCESSING, 'lease_owner' => $this->owner];
    }

    /**
     * @throws InvalidConfigurationException
     */
    private function collection(): Collection
    {
        return $this->connection()->getCollection(DurableSync::collection());
    }

    /**
     * @throws InvalidConfigurationException
     */
    private function connection(): MongoConnection
    {
        $connection = DB::connection($this->connectionName);
        if (! $connection instanceof MongoConnection) {
            throw new InvalidConfigurationException("The outbox needs a MongoDB connection, '{$this->connectionName}' is not one.");
        }

        return $connection;
    }

    private static function maxAttempts(): int
    {
        return self::config('max_attempts', 5, 1);
    }

    /**
     * An integer setting of the outbox configuration, at least $min.
     */
    private static function config(string $key, int $default, int $min): int
    {
        $value = config("laravel-mongo-auto-sync.outbox.{$key}", $default);

        return max($min, is_numeric($value) ? (int) $value : $default);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function date(DateTimeInterface $date): UTCDateTime
    {
        return new UTCDateTime($date);
    }
}
