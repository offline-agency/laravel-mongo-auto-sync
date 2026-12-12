<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: a global scope whose filter only matches through a case insensitive collation.
 */
class SmpCollated extends MDModel
{
    protected $table = 'smp_collated';

    protected static $unguarded = true;

    protected static function booted(): void
    {
        static::addGlobalScope('collation', function ($builder) {
            $builder->where('name', 'alpha')->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
        });
    }
}
