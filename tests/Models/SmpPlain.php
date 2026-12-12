<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture without scopes or relations.
 */
class SmpPlain extends MDModel
{
    protected $table = 'smp_plain';

    protected static $unguarded = true;
}
