<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Source of the mongo-sync:analyse batching fixtures: embeds many AnaTarget, each of which embeds its sources
 * back in `sources` (EmbedsMany).
 */
class AnaSource extends MDModel
{
    protected $table = 'ana_sources';

    protected $items = [];

    protected $mongoRelation = [
        'targets' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => AnaMini::class,
            'modelTarget' => AnaTarget::class,
            'methodOnTarget' => 'sources',
            'modelOnTarget' => AnaMini::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
    ];

    public function targets()
    {
        return $this->embedsMany(AnaMini::class);
    }
}
