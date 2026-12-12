<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Target of AnaPfxSource on the connection the tests set (table prefix "pfx_": stored in pfx_ana_ci_targets).
 */
class AnaPfxTarget extends MDModel
{
    /** The connection the tests set (one with a table prefix); null: the default connection. */
    public static ?string $testConnection = null;

    protected $table = 'ana_ci_targets';

    protected $items = [];

    public function getConnectionName()
    {
        return static::$testConnection ?? parent::getConnectionName();
    }
}
