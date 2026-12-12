<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

/**
 * An embedded section of NtsCategory (it may embed sections itself: a cycle for nested paths).
 */
class NtsSection extends DefaultMini
{
    protected $items = [
        'title' => [],
    ];

    protected $mongoRelation = [
        'articles' => ['type' => 'EmbedsMany', 'model' => NtsMiniArticle::class, 'has-target' => false],
        'lead' => ['type' => 'EmbedsOne', 'model' => NtsMiniArticle::class, 'has-target' => false],
        'rows' => ['type' => 'EmbedsMany', 'model' => NtsRow::class, 'has-target' => false],
        'children' => ['type' => 'EmbedsMany', 'model' => NtsSection::class, 'has-target' => false],
        'owner' => ['type' => 'HasOne', 'model' => NtsArticle::class, 'has-target' => false],
    ];
}
