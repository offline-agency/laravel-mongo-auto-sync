<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * Mini model of the analyse batching fixtures (only its ref_id is read by mongo-sync:analyse).
 */
class AnaMini extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
    ];
}
