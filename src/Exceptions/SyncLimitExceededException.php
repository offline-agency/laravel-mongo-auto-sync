<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * A write would go past one of the opt-in growth limits of the `limits` configuration: it is rejected before the
 * first write it guards (no silent truncation). The message names the limit, the relationship and the counts, never
 * an id or a value of the payload.
 */
class SyncLimitExceededException extends InvalidRequestException
{
    public function __construct(
        public readonly string $limit,
        public readonly int $maximum,
        public readonly int $actual,
        string $message,
    ) {
        parent::__construct($message);
    }
}
