<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NstMiniBox extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'label' => [],
    ];

    protected $mongoRelation = [
        'tags' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => NstMiniTag::class,
            'has-target' => false,
        ],
    ];

    public function tags()
    {
        return $this->embedsMany(NstMiniTag::class);
    }
}
