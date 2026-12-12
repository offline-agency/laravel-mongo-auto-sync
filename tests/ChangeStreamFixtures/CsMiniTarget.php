<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class CsMiniTarget extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
