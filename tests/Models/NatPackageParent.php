<?php

namespace Tests\Models;

use OfflineAgency\MongoAutoSync\Eloquent\Model as BaseModel;

/**
 * Package parent of the native interoperability tests (Compatibility\NativeInteroperabilityTest): an EmbedsMany of
 * lines and an EmbedsOne address, with casts on the embedded models.
 */
class NatPackageParent extends BaseModel
{
    protected $connection = 'mongodb';

    protected $table = 'nat_parents';

    protected $guarded = [];

    protected $casts = ['rank' => 'integer'];

    public function lines()
    {
        return $this->embedsMany(NatPackageLine::class);
    }

    public function address()
    {
        return $this->embedsOne(NatPackageAddress::class);
    }
}
