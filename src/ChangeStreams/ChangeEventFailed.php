<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

use Throwable;

/**
 * Fired by mongo-sync:watch when the sync of a change event still fails after change_streams.event_attempts
 * attempts. $deadLettered: the event was stored in change_streams.failed_collection and the stream went on
 * (on_failure 'dead_letter'); false: the stream stops without its checkpoint (on_failure 'stop').
 */
final class ChangeEventFailed
{
    /**
     * @param  array<string, mixed>  $event  the change event (typeMap array)
     * @param  class-string  $model  the source model of the event's collection
     */
    public function __construct(
        public readonly string $stream,
        public readonly array $event,
        public readonly string $model,
        public readonly Throwable $exception,
        public readonly int $attempts,
        public readonly bool $deadLettered,
    ) {}
}
