<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Parent of referenced WrtChild documents (others) and WrtCodedChild documents (children, a child model with a
 * custom string primary key).
 *
 * @property string $id
 * @property string $name
 */
class WrtCodedParent extends MDModel
{
    protected $table = 'wrt_coded_parents';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        // declared first: its children would be deleted before the cascade reaches 'children'
        'others' => [
            'type' => 'HasMany',
            'model' => WrtChild::class,
            'has-target' => false,
            'foreignKey' => 'wrt_coded_parent_id',
            'onParentDelete' => 'delete',
        ],
        'children' => [
            'type' => 'HasMany',
            'model' => WrtCodedChild::class,
            'has-target' => false,
            'foreignKey' => 'wrt_coded_parent_id',
            'onParentDelete' => 'delete',
        ],
    ];

    public function others()
    {
        return $this->hasMany(WrtChild::class, 'wrt_coded_parent_id');
    }

    public function children()
    {
        return $this->hasMany(WrtCodedChild::class, 'wrt_coded_parent_id');
    }
}
