<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class CsSourceTwin extends MDModel
{
    protected $table = 'cs_sources';
}
