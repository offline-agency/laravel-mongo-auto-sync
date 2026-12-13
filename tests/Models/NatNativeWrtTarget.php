<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model as BaseModel;

/**
 * A native laravel-mongodb model over the collection of WrtTarget: reads the copies the package sync writes.
 */
class NatNativeWrtTarget extends BaseModel
{
    protected $connection = 'mongodb';

    protected $table = 'wrt_targets';

    protected $guarded = [];

    public function sources()
    {
        return $this->embedsMany(NatNativeCopy::class);
    }
}
