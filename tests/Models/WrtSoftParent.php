<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Soft-deletable parent whose children (WrtScopedChild) are only visible while it is (global scope whereHas).
 *
 * @property string $id
 * @property string $name
 */
class WrtSoftParent extends MDModel
{
    use SoftDeletes;

    protected $table = 'wrt_soft_parents';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'children' => [
            'type' => 'HasMany',
            'model' => WrtScopedChild::class,
            'has-target' => false,
            'foreignKey' => 'wrt_soft_parent_id',
            'onParentDelete' => 'delete',
        ],
    ];

    public function children()
    {
        return $this->hasMany(WrtScopedChild::class, 'wrt_soft_parent_id');
    }
}
