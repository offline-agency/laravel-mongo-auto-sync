<?php

namespace Tests\Models;

use MongoDB\Laravel\Query\Builder as QueryBuilder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture whose query builder get() keeps only the rows marked as kept.
 */
class SmpCustomQuery extends MDModel
{
    protected $table = 'smp_custom_query';

    protected static $unguarded = true;

    /**
     * {@inheritdoc}
     */
    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        return new class($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()) extends QueryBuilder
        {
            public function get($columns = [])
            {
                return parent::get($columns)->filter(fn ($row) => (((array) $row)['kept'] ?? false) === true)->values();
            }
        };
    }
}
