<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * A model whose save() reports success without sending an insert command for its own collection: the benchmark
 * cannot record the _id of what it inserted.
 */
class ConUnrecordedInsert extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'con_unrecorded_inserts';

    public function save(array $options = []): bool
    {
        $this->getConnection()->getCollection('con_unrecorded_elsewhere')->insertOne(['marker' => true]);

        return true;
    }
}
