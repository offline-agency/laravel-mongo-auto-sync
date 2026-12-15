<?php

namespace OfflineAgency\MongoAutoSync\Exceptions;

/**
 * The change stream adapter (mongo-sync:watch) cannot go on without losing events: the stream was invalidated
 * (a watched collection or the database was dropped or renamed), its resume token is no longer in the oplog, or an
 * event needs a pre-image the server did not record. The targets must be reconciled (mongo-sync:analyse --fix) and
 * the adapter restarted from a new starting point (--reset).
 */
class ChangeStreamResyncRequiredException extends MongoAutoSyncException
{
    //
}
