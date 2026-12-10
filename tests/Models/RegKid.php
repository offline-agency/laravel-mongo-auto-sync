<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Regression fixture: a referenced child with its own referenced children and a synced target.
 */
class RegKid extends MDModel
{
    protected $table = 'reg_kids';

    protected $items = ['title' => []];

    protected $mongoRelation = [
        'grands' => ['type' => 'HasMany', 'model' => RegGrand::class, 'has-target' => false, 'foreignKey' => 'reg_kid_id', 'onParentDelete' => 'delete'],
        'tags' => ['type' => 'EmbedsMany', 'model' => RegMiniTag::class, 'modelTarget' => RegTag::class, 'methodOnTarget' => 'kids', 'modelOnTarget' => RegMiniKid::class, 'typeOnTarget' => 'EmbedsMany'],
    ];

    public function grands()
    {
        return $this->hasMany(RegGrand::class, 'reg_kid_id');
    }

    public function tags()
    {
        return $this->embedsMany(RegMiniTag::class);
    }
}
