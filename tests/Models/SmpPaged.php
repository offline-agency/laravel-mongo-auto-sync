<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: a global scope that filters, projects, sorts and pages (skip 1, limit 3).
 */
class SmpPaged extends MDModel
{
    protected $table = 'smp_paged';

    protected static $unguarded = true;

    protected static function booted(): void
    {
        static::addGlobalScope('page', function ($builder) {
            $builder->select(['name', 'rank'])->where('kind', 'keep')->orderBy('rank', 'desc')->skip(1)->limit(3);
        });
    }
}
