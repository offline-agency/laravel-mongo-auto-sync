<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Owner of the sampling fixtures (eager loaded by SmpItem::$with).
 */
class SmpOwner extends MDModel
{
    protected $table = 'smp_owners';

    protected static $unguarded = true;
}
