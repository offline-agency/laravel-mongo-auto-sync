<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NstMiniTag extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'text' => [],
    ];
}
