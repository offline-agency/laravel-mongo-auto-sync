<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: a global scope that registers an after query callback on the underlying MongoDB query builder,
 * keeping only the rows marked as kept.
 */
class SmpBaseAfterQuery extends MDModel
{
    protected $table = 'smp_base_after_query';

    protected static $unguarded = true;

    protected static function booted(): void
    {
        static::addGlobalScope('kept', function ($builder) {
            $builder->getQuery()->afterQuery(fn ($rows) => $rows->filter(fn ($row) => ($row['kept'] ?? false) === true)->values());
        });
    }
}
