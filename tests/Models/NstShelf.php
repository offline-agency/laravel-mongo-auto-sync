<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A document with an embedded list whose items have their own relationship (see RelationshipRequestValidationTest).
 */
class NstShelf extends MDModel
{
    protected $table = 'nst_shelves';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'boxes' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => NstMiniBox::class,
            'has-target' => false,
        ],
    ];

    public function boxes()
    {
        return $this->embedsMany(NstMiniBox::class);
    }
}
