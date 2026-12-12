<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model;

/** A laravel-mongodb model keyed by its document _id whose delete is cancelled by a `deleting` listener. */
class ConSoftCancelled extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'con_soft_cancelled';

    protected static function booted(): void
    {
        static::deleting(fn () => false);
    }
}
