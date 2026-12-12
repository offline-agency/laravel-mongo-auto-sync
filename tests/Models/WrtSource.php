<?php

namespace Tests\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Source of the "writes" tests: its mini model is copied on WrtTarget documents (EmbedsMany 'sources' through
 * 'targets', EmbedsOne 'main_source' through 'main').
 *
 * @property string $id
 * @property string $name
 */
class WrtSource extends MDModel
{
    /**
     * @var (Closure(Builder<WrtSource>): mixed)|null a global scope the tests configure (a collation...)
     */
    public static ?Closure $scope = null;

    protected $table = 'wrt_sources';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'targets' => [
            'type' => 'EmbedsMany',
            'model' => WrtMiniTarget::class,
            'modelTarget' => WrtTarget::class,
            'methodOnTarget' => 'sources',
            'modelOnTarget' => WrtMiniSource::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
        'main' => [
            'type' => 'EmbedsOne',
            'model' => WrtMiniTarget::class,
            'modelTarget' => WrtTarget::class,
            'methodOnTarget' => 'main_source',
            'modelOnTarget' => WrtMiniSource::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('wrt', function (Builder $builder) {
            if (static::$scope !== null) {
                (static::$scope)($builder);
            }
        });
    }

    public function targets()
    {
        return $this->embedsMany(WrtMiniTarget::class);
    }

    public function main()
    {
        return $this->embedsOne(WrtMiniTarget::class);
    }
}
