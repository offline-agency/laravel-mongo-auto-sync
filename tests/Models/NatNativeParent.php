<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model as BaseModel;

/**
 * Native parent of the native interoperability tests (Compatibility\NativeInteroperabilityTest): an EmbedsMany of
 * lines and an EmbedsOne address, with casts on the embedded models.
 */
class NatNativeParent extends BaseModel
{
    protected $connection = 'mongodb';

    protected $table = 'nat_parents';

    protected $guarded = [];

    protected $casts = ['rank' => 'integer'];

    public function lines()
    {
        return $this->embedsMany(NatNativeLine::class);
    }

    public function address()
    {
        return $this->embedsOne(NatNativeAddress::class);
    }
}
