<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Collection;
use OfflineAgency\MongoAutoSync\Extensions\MongoCollection;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Sampling fixture whose collection keeps only the first model of a read.
 */
class SmpFirstOnly extends MDModel
{
    protected $table = 'smp_first_only';

    protected static $unguarded = true;

    /**
     * @param  array<int, mixed>  $models
     * @return Collection<int, static>
     */
    public function newCollection(array $models = [])
    {
        /** @var Collection<int, static> $collection */
        $collection = new MongoCollection(array_slice($models, 0, 1));

        return $collection;
    }
}
