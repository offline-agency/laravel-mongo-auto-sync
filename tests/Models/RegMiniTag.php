<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class RegMiniTag extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => []];
}
