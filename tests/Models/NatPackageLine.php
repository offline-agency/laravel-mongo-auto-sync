<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Eloquent\Model as BaseModel;

class NatPackageLine extends BaseModel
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
