<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\SoftDeletes;

class ConTenantSoftKey extends ConTenantKey
{
    use SoftDeletes;

    protected $table = 'con_tenant_soft_keys';
}
