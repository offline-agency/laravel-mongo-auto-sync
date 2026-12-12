<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Target of AnaCiSource, stored in a collection the tests create with a case-insensitive default collation.
 */
class AnaCiTarget extends MDModel
{
    protected $table = 'ana_ci_targets';

    protected $items = [];
}
