<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class RegMiniDoc extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => [], 'status' => []];
}
