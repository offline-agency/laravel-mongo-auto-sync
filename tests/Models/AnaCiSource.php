<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Source of the collection-collation fixtures: embeds many AnaCiTarget, each of which embeds its sources back in
 * `sources` (EmbedsMany).
 */
class AnaCiSource extends MDModel
{
    protected $table = 'ana_ci_sources';

    protected $items = [];

    protected $mongoRelation = [
        'targets' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => AnaMini::class,
            'modelTarget' => AnaCiTarget::class,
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
