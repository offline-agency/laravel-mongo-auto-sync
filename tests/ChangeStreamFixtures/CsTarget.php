<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Target of CsSource, and the source of its own 'owner' relation (copied at CsSource::owned_targets): watching both
 * collections is the loop case.
 */
class CsTarget extends MDModel
{
    protected $table = 'cs_targets';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'sources' => ['type' => 'EmbedsMany', 'model' => CsMiniSource::class, 'has-target' => false],
        'main_source' => ['type' => 'EmbedsOne', 'model' => CsMiniSource::class, 'has-target' => false],
        'owner' => [
            'type' => 'EmbedsOne',
            'model' => CsMiniSource::class,
            'modelTarget' => CsSource::class,
            'methodOnTarget' => 'owned_targets',
            'modelOnTarget' => CsMiniTarget::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
    ];
}
