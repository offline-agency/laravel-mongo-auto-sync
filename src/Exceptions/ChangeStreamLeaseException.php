<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * Another process runs the mongo-sync:watch stream of this name: it holds the lease (the process that asked for it
 * exits, or waits with --wait), or it took the lease over from this process (which stops without moving the
 * checkpoint).
 */
class ChangeStreamLeaseException extends MongoAutoSyncException
{
    //
}
