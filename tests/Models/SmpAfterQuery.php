<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: a global scope that registers an after query callback keeping only the rows marked as kept
 * (Eloquent's get() does not run the callbacks that global scopes register).
 */
class SmpAfterQuery extends MDModel
{
    protected $table = 'smp_after_query';

    protected static $unguarded = true;

    protected static function booted(): void
    {
        static::addGlobalScope('kept', function ($builder) {
            $builder->afterQuery(fn ($models) => $models->filter(fn ($model) => $model->kept === true)->values());
        });
    }
}
