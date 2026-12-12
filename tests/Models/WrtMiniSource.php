<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * Mini model of a WrtSource written on its WrtTarget documents.
 *
 * @property string $ref_id
 * @property string $name
 */
class WrtMiniSource extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
