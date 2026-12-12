<?php

namespace Tests\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Target of the mongo-sync:analyse batching fixtures. A test sets $scope to give it a global scope (limit, sort,
 * collation, projection...) and resets it to null afterwards.
 */
class AnaTarget extends MDModel
{
    /** @var (Closure(Builder<AnaTarget>): mixed)|null */
    public static ?Closure $scope = null;

    protected $table = 'ana_targets';

    protected $items = [];

    protected static function booted(): void
    {
        static::addGlobalScope('ana', function (Builder $builder) {
            if (static::$scope !== null) {
                (static::$scope)($builder);
            }
        });
    }
}
