<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class RegGrand extends MDModel
{
    protected $table = 'reg_grands';

    protected $items = ['title' => []];
}
