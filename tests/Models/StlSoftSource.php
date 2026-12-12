<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Soft-deletable source of the stale-write tests: its mini model (WrtMiniSource) is copied on WrtTarget documents
 * (EmbedsMany 'sources' through 'targets', EmbedsOne 'main_source' through 'main').
 *
 * @property string $id
 * @property string $name
 */
class StlSoftSource extends MDModel
{
    use SoftDeletes;

    protected $table = 'stl_soft_sources';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'targets' => [
            'type' => 'EmbedsMany',
            'model' => WrtMiniTarget::class,
            'modelTarget' => WrtTarget::class,
            'methodOnTarget' => 'sources',
            'modelOnTarget' => WrtMiniSource::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
        'main' => [
            'type' => 'EmbedsOne',
            'model' => WrtMiniTarget::class,
            'modelTarget' => WrtTarget::class,
            'methodOnTarget' => 'main_source',
            'modelOnTarget' => WrtMiniSource::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function targets()
    {
        return $this->embedsMany(WrtMiniTarget::class);
    }

    public function main()
    {
        return $this->embedsOne(WrtMiniTarget::class);
    }
}
