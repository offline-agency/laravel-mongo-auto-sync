<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model as BaseModel;

class NatNativeAddress extends BaseModel
{
    protected $connection = 'mongodb';

    protected $guarded = [];

    protected $casts = ['zip' => 'integer', 'verified_at' => 'datetime'];
}
