<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\SoftDeletes;
use MongoDB\Laravel\Relations\BelongsTo;
use MongoDB\Laravel\Relations\HasMany;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture: soft deletes, a tenant global scope and two default eager loaded relations.
 */
class SmpItem extends MDModel
{
    use SoftDeletes;

    /**
     * The active tenant: when set, a global scope only reads the documents of that tenant.
     */
    public static ?string $tenant = null;

    protected $table = 'smp_items';

    protected static $unguarded = true;

    protected $with = ['owner', 'notes'];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function ($builder) {
            if (self::$tenant !== null) {
                $builder->where('tenant', self::$tenant);
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(SmpOwner::class, 'owner_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(SmpNote::class, 'item_id');
    }
}
