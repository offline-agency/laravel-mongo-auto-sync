<?php

namespace Tests\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Referenced child of WrtParent. $scope, when set, is a global scope the tests configure.
 *
 * @property string $id
 * @property string $title
 * @property int|null $rank
 */
class WrtChild extends MDModel
{
    use ReshapesResults;

    /**
     * @var (Closure(Builder<WrtChild>): mixed)|null
     */
    public static ?Closure $scope = null;

    protected $table = 'wrt_children';

    protected $items = [
        'title' => [],
        'rank' => [],
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('wrt', function (Builder $builder) {
            if (static::$scope !== null) {
                (static::$scope)($builder);
            }
        });
    }
}
