<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class NtsRow extends DefaultMini
{
    protected $items = [
        'label' => [],
    ];

    protected $mongoRelation = [
        'articles' => ['type' => 'EmbedsMany', 'model' => NtsMiniArticle::class, 'has-target' => false],
    ];
}
