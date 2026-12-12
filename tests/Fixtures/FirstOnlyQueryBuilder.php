<?php

namespace Tests\Fixtures;

use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;

/**
 * A query builder whose get() keeps the first document only.
 */
class FirstOnlyQueryBuilder extends MongoQueryBuilder
{
    public function get($columns = [])
    {
        return parent::get($columns)->take(1);
    }
}
