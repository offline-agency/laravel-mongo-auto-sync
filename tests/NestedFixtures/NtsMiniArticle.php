<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NtsMiniArticle extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
