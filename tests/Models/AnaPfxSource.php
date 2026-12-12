<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Source of the prefixed-connection collation fixtures (stored in pfx_ana_ci_sources): embeds many AnaPfxTarget,
 * each of which embeds its sources back in `sources` (EmbedsMany).
 */
class AnaPfxSource extends MDModel
{
    /** The connection the tests set (one with a table prefix); null: the default connection. */
    public static ?string $testConnection = null;

    protected $table = 'ana_ci_sources';

    protected $items = [];

    public function getConnectionName()
    {
        return static::$testConnection ?? parent::getConnectionName();
    }

    protected $mongoRelation = [
        'targets' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => AnaMini::class,
            'modelTarget' => AnaPfxTarget::class,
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
