<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model as BaseModel;

class NatNativeCopy extends BaseModel
{
    protected $connection = 'mongodb';

    protected $guarded = [];
}
