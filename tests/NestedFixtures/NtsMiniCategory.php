<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NtsMiniCategory extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
