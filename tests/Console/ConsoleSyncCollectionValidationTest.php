<?php

use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;

test('sync-collection rejects a class that is not an Eloquent model', function (string $class) {
    Queue::fake();

    expect(Artisan::call('mongo-sync:sync-collection', ['model' => $class]))->toBe(1)
        ->and(Artisan::output())->toContain("Class $class is not an Eloquent model.");
    Queue::assertNotPushed(SyncTargetJob::class);
})->with([
    'stdClass' => [stdClass::class],
    'an exception' => [RuntimeException::class],
    'an interface' => [Countable::class],
]);

test('sync-collection rejects an abstract model class', function () {
    Queue::fake();

    expect(Artisan::call('mongo-sync:sync-collection', ['model' => EloquentModel::class]))->toBe(1)
        ->and(Artisan::output())->toContain('Class '.EloquentModel::class.' is not an Eloquent model.');
    Queue::assertNotPushed(SyncTargetJob::class);
});
