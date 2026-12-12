<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A model keyed by a tenant-scoped code: the same code exists in several tenants, only the global scope tells
 * them apart (the benchmark must never write a document of another tenant).
 */
class ConTenantKey extends MDModel
{
    protected $table = 'con_tenant_keys';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected static $unguarded = true;

    public static string $tenant = 'a';

    public static int $next = 0;

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', fn (Builder $query) => $query->where('tenant', static::$tenant));
        static::creating(function (self $model) {
            $model->setAttribute('tenant', $model->getAttribute('tenant') ?? static::$tenant);
            $model->setAttribute('code', $model->getAttribute('code') ?? 'K'.(++static::$next));
        });
    }
}
