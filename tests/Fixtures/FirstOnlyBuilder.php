<?php

namespace Tests\Fixtures;

use OfflineAgency\MongoAutoSync\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * An Eloquent builder whose get() keeps the first model only.
 *
 * @extends Builder<MDModel>
 */
class FirstOnlyBuilder extends Builder
{
    public function get($columns = ['*'])
    {
        return parent::get($columns)->take(1);
    }
}
