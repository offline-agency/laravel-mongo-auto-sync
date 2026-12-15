<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A model on another connection than CsSource, and one over the collection of CsSource.
 */
class CsOther extends MDModel
{
    protected $connection = 'mongodb2';

    protected $table = 'cs_other';
}
