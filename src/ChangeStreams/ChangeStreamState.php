<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use OfflineAgency\MongoAutoSync\Exceptions\ChangeStreamLeaseException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;

/**
 * The stored state of one mongo-sync:watch stream (one document per --name in change_streams.state_collection): the
 * resume token, the lease of the process that runs the stream, and what the status report shows.
 *
 * The lease makes one process the owner of a stream: another process started with the same --name waits (or
 * exits) until the lease expires, so it can stand by for the owner. Lease times are the server's clock ($$NOW), so
 * the clocks of the hosts do not matter. Every checkpoint is written only while this process still owns the lease:
 * a process that lost it (paused longer than the lease, then resumed) cannot move the checkpoint of its successor.
 *
 * @internal
 */
final class ChangeStreamState
{
    private const TYPEMAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    public function __construct(private readonly Collection $collection, private readonly string $name, private readonly string $owner) {}

    /**
     * An identifier of this process: host, pid and a random suffix (a pid can be reused after a restart).
     */
    public static function ownerId(): string
    {
        return gethostname().':'.getmypid().':'.bin2hex(random_bytes(4));
    }

    /**
     * Take the lease for $seconds, unless another process holds an unexpired one.
     *
     * @return array<string, mixed>|null null when acquired, else the stored state of the holder
     */
    public function acquire(int $seconds): ?array
    {
        // the document of the stream first (an upsert cannot match on $$NOW), then the lease if it is free or expired
        $this->collection->updateOne(['_id' => $this->name], ['$setOnInsert' => ['owner' => null]], ['upsert' => true]);
        $taken = $this->collection->updateOne(
            ['_id' => $this->name, '$or' => [['owner' => $this->owner], ['owner' => null], ['$expr' => ['$lt' => ['$lease_until', '$$NOW']]]]],
            [['$set' => ['owner' => ['$literal' => $this->owner], 'lease_until' => ['$add' => ['$$NOW', $seconds * 1000]]]]],
        );

        return $taken->getMatchedCount() === 1 ? null : ($this->read() ?? []);
    }

    /**
     * Extend the lease.
     *
     * @throws ChangeStreamLeaseException when another process took it over
     */
    public function renew(int $seconds): void
    {
        $this->write([['$set' => ['lease_until' => ['$add' => ['$$NOW', $seconds * 1000]]]]]);
    }

    /**
     * Store the resume token after the work of the events before it, and extend the lease.
     *
     * @param  list<string>  $collections
     *
     * @throws ChangeStreamLeaseException when another process took the lease over
     */
    public function checkpoint(mixed $token, array $collections, ?UTCDateTime $eventTime, int $seconds): void
    {
        $set = [
            'token' => ['$literal' => $token],
            'collections' => ['$literal' => $collections],
            'updated_at' => '$$NOW',
            'lease_until' => ['$add' => ['$$NOW', $seconds * 1000]],
        ];
        if ($eventTime !== null) {
            $set['event_time'] = ['$literal' => $eventTime];
        }
        $this->write([['$set' => $set]]);
    }

    /**
     * Forget the resume token (--reset): the stream starts from now.
     *
     * @throws ChangeStreamLeaseException
     */
    public function forget(): void
    {
        $this->write([['$unset' => ['token', 'event_time']]]);
    }

    /**
     * Give the lease up (a clean stop): a process standing by takes over at once.
     */
    public function release(): void
    {
        $this->collection->updateOne(['_id' => $this->name, 'owner' => $this->owner], ['$set' => ['owner' => null, 'lease_until' => null]]);
    }

    public function token(): mixed
    {
        return $this->read()['token'] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        $document = $this->collection->findOne(['_id' => $this->name], ['typeMap' => self::TYPEMAP]);

        return is_array($document) ? SyncHelper::attributes($document) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $pipeline
     *
     * @throws ChangeStreamLeaseException
     */
    private function write(array $pipeline): void
    {
        if ($this->collection->updateOne(['_id' => $this->name, 'owner' => $this->owner], $pipeline)->getMatchedCount() === 0) {
            throw new ChangeStreamLeaseException("Stream '{$this->name}' is now run by another process (the lease of this one expired): this process stops without moving its checkpoint.");
        }
    }
}
