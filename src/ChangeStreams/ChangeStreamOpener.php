<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

use MongoDB\ChangeStream;
use MongoDB\Database;

/**
 * Opens the change stream of mongo-sync:watch (resolved from the container, so it can be replaced).
 *
 * @internal
 */
class ChangeStreamOpener
{
    /**
     * @param  list<array<string, mixed>>  $pipeline
     * @param  array<string, mixed>  $options
     */
    public function open(Database $database, array $pipeline, array $options): ChangeStream
    {
        return $database->watch($pipeline, $options);
    }
}
