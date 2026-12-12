<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model;

/** A laravel-mongodb model (not an MDModel) keyed by its document _id. */
class ConPlainDefaultKey extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'con_plain_default_keys';
}
