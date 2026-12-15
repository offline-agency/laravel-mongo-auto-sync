<?php

namespace Tests\ChangeStreamFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Source of the change stream tests: copied on CsTarget ('sources' through 'targets', 'main_source' through 'main').
 */
class CsSource extends MDModel
{
    protected $table = 'cs_sources';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'targets' => [
            'type' => 'EmbedsMany',
            'model' => CsMiniTarget::class,
            'modelTarget' => CsTarget::class,
            'methodOnTarget' => 'sources',
            'modelOnTarget' => CsMiniSource::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
        'main' => [
            'type' => 'EmbedsOne',
            'model' => CsMiniTarget::class,
            'modelTarget' => CsTarget::class,
            'methodOnTarget' => 'main_source',
            'modelOnTarget' => CsMiniSource::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
        'owned_targets' => [
            'type' => 'EmbedsMany',
            'model' => CsMiniTarget::class,
            'has-target' => false,
        ],
    ];
}
