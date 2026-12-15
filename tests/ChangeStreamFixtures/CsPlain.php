<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A watched model without relationships, timestamps or a shared collection.
 */
class CsPlain extends MDModel
{
    public $timestamps = false;

    protected $table = 'cs_plain';

    protected $items = [
        'name' => [],
    ];
}
