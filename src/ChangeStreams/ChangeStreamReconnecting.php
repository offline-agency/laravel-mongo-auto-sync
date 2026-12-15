<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

use Throwable;

/**
 * Fired by mongo-sync:watch when the stream failed with a transient error (network, failover, a resumable server
 * error) and is opened again, after $delayMs, from the last stored resume token.
 */
final class ChangeStreamReconnecting
{
    public function __construct(
        public readonly string $stream,
        public readonly int $attempt,
        public readonly int $delayMs,
        public readonly Throwable $exception,
    ) {}
}
