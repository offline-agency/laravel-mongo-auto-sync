<?php

namespace Tests\Models;

use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Parent of referenced WrtChild documents. $childrenScope / $singleScope, when set, add conditions or a query shape
 * (sort, limit, collation...) to the declared relation.
 *
 * @property string $id
 * @property string $name
 */
class WrtParent extends MDModel
{
    /**
     * @var (Closure(HasMany<WrtChild, WrtParent>): mixed)|null
     */
    public static ?Closure $childrenScope = null;

    /**
     * @var (Closure(HasOne<WrtChild, WrtParent>): mixed)|null
     */
    public static ?Closure $singleScope = null;

    protected $table = 'wrt_parents';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'children' => [
            'type' => 'HasMany',
            'model' => WrtChild::class,
            'has-target' => false,
            'foreignKey' => 'wrt_parent_id',
            'onParentDelete' => 'delete',
        ],
        'single' => [
            'type' => 'HasOne',
            'model' => WrtChild::class,
            'has-target' => false,
            'foreignKey' => 'wrt_single_id',
            'onParentDelete' => 'delete',
        ],
    ];

    public function children()
    {
        $relation = $this->hasMany(WrtChild::class, 'wrt_parent_id');
        if (static::$childrenScope !== null) {
            (static::$childrenScope)($relation);
        }

        return $relation;
    }

    public function single()
    {
        $relation = $this->hasOne(WrtChild::class, 'wrt_single_id');
        if (static::$singleScope !== null) {
            (static::$singleScope)($relation);
        }

        return $relation;
    }
}
