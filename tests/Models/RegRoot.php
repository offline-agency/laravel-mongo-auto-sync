<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Regression fixture: RegRoot -> RegKid -> RegGrand, every level deleted with its parent.
 */
class RegRoot extends MDModel
{
    protected $table = 'reg_roots';

    protected $items = ['name' => []];

    protected $mongoRelation = [
        'kids' => ['type' => 'HasMany', 'model' => RegKid::class, 'has-target' => false, 'foreignKey' => 'reg_root_id', 'onParentDelete' => 'delete'],
    ];

    public function kids()
    {
        return $this->hasMany(RegKid::class, 'reg_root_id');
    }
}
