<?php

namespace Tests\Models;

use Closure;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: a global scope that counts how many times it is applied and can shape the query.
 */
class SmpCounted extends MDModel
{
    public static int $applied = 0;

    public static ?Closure $shape = null;

    protected $table = 'smp_counted';

    protected static $unguarded = true;

    protected static function booted(): void
    {
        static::addGlobalScope('counted', function ($builder) {
            self::$applied++;
            if (self::$shape !== null) {
                (self::$shape)($builder);
            }
        });
    }
}
