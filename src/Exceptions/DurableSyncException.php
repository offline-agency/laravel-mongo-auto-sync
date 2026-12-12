<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * Durable background sync (durable_sync = 'outbox') cannot record the outbox intent atomically with the source
 * write, for example on a standalone MongoDB server: nothing is written.
 */
class DurableSyncException extends MongoAutoSyncException
{
    //
}
