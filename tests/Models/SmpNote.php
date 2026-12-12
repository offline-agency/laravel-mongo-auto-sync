<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Note of a SmpItem (eager loaded by SmpItem::$with).
 */
class SmpNote extends MDModel
{
    protected $table = 'smp_notes';

    protected static $unguarded = true;
}
