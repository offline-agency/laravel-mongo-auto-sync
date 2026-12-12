<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * Mini model of a WrtTarget embedded in a WrtSource.
 *
 * @property string $ref_id
 * @property string $name
 */
class WrtMiniTarget extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
