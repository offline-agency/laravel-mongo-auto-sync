<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: a builder whose get() keeps only the rows marked as kept.
 */
class SmpCustomGet extends MDModel
{
    protected $table = 'smp_custom_get';

    protected static $unguarded = true;

    /**
     * {@inheritdoc}
     */
    public function newEloquentBuilder($query)
    {
        return new class($query) extends Builder
        {
            public function get($columns = ['*'])
            {
                return parent::get($columns)->filter(fn ($model) => $model->kept === true)->values();
            }
        };
    }
}
