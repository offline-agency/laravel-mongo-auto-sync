<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Child visible only while its parent is (global scope whereHas('parent'), the parent being soft-deletable).
 *
 * @property string $id
 * @property string $title
 */
class WrtScopedChild extends MDModel
{
    protected $table = 'wrt_scoped_children';

    protected $items = [
        'title' => [],
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('live-parent', fn (Builder $builder) => $builder->whereHas('parent'));
    }

    public function parent()
    {
        return $this->belongsTo(WrtSoftParent::class, 'wrt_soft_parent_id');
    }
}
