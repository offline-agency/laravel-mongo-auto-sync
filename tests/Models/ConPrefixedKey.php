<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model;

/** A laravel-mongodb model keyed by its document _id, on the connection the tests set (one with a table prefix). */
class ConPrefixedKey extends Model
{
    public static ?string $testConnection = null;

    protected $table = 'con_prefixed_keys';

    public function getConnectionName()
    {
        return static::$testConnection ?? parent::getConnectionName();
    }
}
