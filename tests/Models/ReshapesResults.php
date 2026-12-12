<?php

namespace Tests\Models;

use Tests\Fixtures\FirstOnlyBuilder;
use Tests\Fixtures\FirstOnlyQueryBuilder;

/**
 * Lets a test give a fixture model a read path that keeps only the first result of a query: its Eloquent builder
 * ('builder') or its query builder ('query'); null (the default) keeps the package's own classes. TestCase resets
 * it before every test. (A model overriding newCollection() cannot switch it off: see WrtCollTarget.)
 */
trait ReshapesResults
{
    /** @var 'builder'|'query'|null */
    public static ?string $reshape = null;

    public function newEloquentBuilder($query)
    {
        return static::$reshape === 'builder' ? new FirstOnlyBuilder($query) : parent::newEloquentBuilder($query);
    }

    protected function newBaseQueryBuilder()
    {
        if (static::$reshape !== 'query') {
            return parent::newBaseQueryBuilder();
        }
        $connection = $this->getConnection();

        return new FirstOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }
}
