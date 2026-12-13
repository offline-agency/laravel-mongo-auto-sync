<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model as BaseModel;

class NatNativeLine extends BaseModel
{
    protected $connection = 'mongodb';

    protected $guarded = [];

    protected $casts = [
        'qty' => 'integer',
        'price' => 'float',
        'active' => 'boolean',
        'shipped_at' => 'datetime',
        'tags' => 'array',
    ];
}
