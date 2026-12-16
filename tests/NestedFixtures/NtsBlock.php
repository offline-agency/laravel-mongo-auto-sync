<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NtsBlock extends DefaultMini
{
    protected $items = [
        'kind' => [],
    ];

    protected $mongoRelation = [
        'pick' => ['type' => 'EmbedsOne', 'model' => NtsMiniArticle::class, 'has-target' => false],
    ];
}
