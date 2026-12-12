<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Eloquent\Model as BaseModel;

class NatPackageAddress extends BaseModel
{
    protected $connection = 'mongodb';

    protected $guarded = [];

    protected $casts = ['zip' => 'integer', 'verified_at' => 'datetime'];
}
