<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A watched model with referenced children (HasMany): mongo-sync:watch reports that it does not sync them.
 */
class CsParent extends MDModel
{
    protected $table = 'cs_parents';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'children' => ['type' => 'HasMany', 'model' => CsPlain::class, 'has-target' => false, 'foreignKey' => 'parent_id'],
    ];
}
