<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * Security regression tests (docs/4.x/security.md): what an untrusted request can and cannot write through
 * storeWithSync() / updateWithSync(). Every test locks in behaviour that is correct in 4.1.
 */

const SECURITY_SECRET = 's3cr3t-value-never-logged';

/**
 * @return array<string, mixed>
 */
function securityRaw(string $collection, string $id): array
{
    return (array) DB::connection('mongodb')->getCollection($collection)
        ->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

function securityInsertTarget(): string
{
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => []]);

    return (string) $id;
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'jobs'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

it('stores only the declared items of the source, whatever else the request carries', function () {
    $source = (new WrtSource)->storeWithSync(new Request([
        'name' => 'S',
        'is_admin' => true,
        'role' => 'admin',
        'targets' => '[]',
        'main' => null,
    ]));

    $stored = securityRaw('wrt_sources', $source->id);
    expect($stored)->not->toHaveKey('is_admin')
        ->and($stored)->not->toHaveKey('role')
        ->and($stored['name'])->toBe('S');

    $source->updateWithSync(new Request(['name' => 'S2', 'is_admin' => true, 'targets' => '[]', 'main' => null]));

    expect(securityRaw('wrt_sources', $source->id))->not->toHaveKey('is_admin');
});

it('does not take the key of a new source from the request', function () {
    $taken = (string) new ObjectId;

    $source = (new WrtSource)->storeWithSync(new Request(['_id' => $taken, 'id' => $taken, 'name' => 'S', 'targets' => '[]', 'main' => null]));

    expect($source->id)->not->toBe($taken)
        ->and(DB::connection('mongodb')->getCollection('wrt_sources')->countDocuments(['_id' => new ObjectId($taken)]))->toBe(0);
});

it('stores only the items of the mini model from an embedded relationship document', function () {
    $targetId = securityInsertTarget();

    $source = (new WrtSource)->storeWithSync(new Request([
        'name' => 'S',
        'targets' => json_encode([['ref_id' => $targetId, 'name' => 'T', 'is_admin' => true, 'owner_id' => 'x']]),
        'main' => null,
    ]));

    expect(securityRaw('wrt_sources', $source->id)['targets'])->toBe([['ref_id' => $targetId, 'name' => 'T']])
        ->and(securityRaw('wrt_targets', $targetId)['sources'])->toBe([['ref_id' => $source->id, 'name' => 'S']]);
});

it('copies the stored source id to the targets on the background path, whatever _id the request sends', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    $targetId = securityInsertTarget();
    $victim = (new WrtSource)->storeWithSync(new Request(['name' => 'Victim', 'targets' => json_encode([['ref_id' => $targetId, 'name' => 'T']]), 'main' => null]));

    $other = (new WrtSource)->storeWithSync(new Request(['_id' => $victim->id, 'name' => 'Other', 'targets' => json_encode([['ref_id' => $targetId, 'name' => 'T']]), 'main' => null]));

    expect(securityRaw('wrt_targets', $targetId)['sources'])->toBe([
        ['ref_id' => $victim->id, 'name' => 'Victim'],
        ['ref_id' => $other->id, 'name' => 'Other'],
    ]);
});

it('logs the class and the key only, never a request value', function () {
    config()->set('laravel-mongo-auto-sync.logging', true);
    $messages = [];
    Log::shouldReceive('debug')->twice()->andReturnUsing(function (string $message) use (&$messages) {
        $messages[] = $message;
    });

    $source = (new WrtSource)->storeWithSync(new Request(['name' => SECURITY_SECRET, 'password' => SECURITY_SECRET, 'targets' => '[]', 'main' => null]));
    $source->updateWithSync(new Request(['name' => SECURITY_SECRET, 'token' => SECURITY_SECRET, 'targets' => '[]', 'main' => null]));

    expect($messages)->toBe([
        'storeWithSync started for model: '.WrtSource::class,
        'updateWithSync started for model: '.WrtSource::class.' with ID: '.$source->id,
    ]);
});

it('queues no request value in the job payload', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    config()->set('queue.default', 'mongodb');
    $targetId = securityInsertTarget();

    (new WrtSource)->storeWithSync(new Request([
        'name' => 'S',
        'password' => SECURITY_SECRET,
        'targets' => json_encode([['ref_id' => $targetId, 'name' => SECURITY_SECRET]]),
        'main' => null,
    ]));

    $payloads = DB::connection('mongodb')->getCollection('jobs')->find()->toArray();
    expect($payloads)->not->toBe([]);
    foreach ($payloads as $job) {
        expect(json_encode($job->getArrayCopy()))->not->toContain(SECURITY_SECRET);
    }
});
