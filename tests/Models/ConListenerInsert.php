<?php

namespace Tests\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * A laravel-mongodb model keyed by its document _id whose `created` listener inserts another document into the
 * model's own collection and one into another collection (when $listen is on).
 */
class ConListenerInsert extends Model
{
    public static bool $listen = false;

    protected $connection = 'mongodb';

    protected $table = 'con_listener_inserts';

    protected static function booted(): void
    {
        static::created(function (self $model) {
            if (static::$listen) {
                $model->getConnection()->getCollection('con_listener_inserts')->insertOne(['by' => 'listener']);
                $model->getConnection()->getCollection('con_listener_elsewhere')->insertOne(['by' => 'listener']);
            }
        });
    }
}
