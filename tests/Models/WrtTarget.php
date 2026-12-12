<?php

namespace Tests\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Target of WrtSource. $scope, when set, is a global scope (tenant, sort, collation...) the tests configure.
 *
 * @property string $id
 * @property string $name
 */
class WrtTarget extends MDModel
{
    use ReshapesResults;

    /**
     * @var (Closure(Builder<WrtTarget>): mixed)|null
     */
    public static ?Closure $scope = null;

    protected $table = 'wrt_targets';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'sources' => [
            'type' => 'EmbedsMany',
            'model' => WrtMiniSource::class,
            'has-target' => false,
        ],
        'main_source' => [
            'type' => 'EmbedsOne',
            'model' => WrtMiniSource::class,
            'has-target' => false,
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

    public function sources()
    {
        return $this->embedsMany(WrtMiniSource::class);
    }

    public function main_source()
    {
        return $this->embedsOne(WrtMiniSource::class);
    }
}
