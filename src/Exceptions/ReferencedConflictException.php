<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * The stored state of a referenced relationship does not allow the requested write (a child changed owner
 * while it was being written, or a HasOne holds several documents): nothing is written for that child.
 */
class ReferencedConflictException extends MongoAutoSyncException
{
    /**
     * A child sent with the revision it was read at (MDModel::SYNC_REVISION) has another revision now.
     */
    public static function changedByAnotherRequest(string $method): self
    {
        return new self("A referenced document of relationship '{$method}' was changed by another request: reload it and retry.");
    }

    /**
     * A new child of a 'clientIds' relationship carries an id that another document already holds.
     */
    public static function idInUse(string $method): self
    {
        return new self("A referenced document of relationship '{$method}' cannot be created: its id is already in use.");
    }
}
