<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NtsMeta extends DefaultMini
{
    protected $items = [
        'note' => [],
    ];

    protected $mongoRelation = [
        'pick' => ['type' => 'EmbedsOne', 'model' => NtsMiniArticle::class, 'has-target' => false],
        'blocks' => ['type' => 'EmbedsMany', 'model' => NtsBlock::class, 'has-target' => false],
    ];
}
