<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture stored through the second connection (the sampling tests point it to another database).
 */
class SmpSecond extends MDModel
{
    protected $connection = 'mongodb2';

    protected $table = 'smp_second';

    protected static $unguarded = true;
}
