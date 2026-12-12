<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\WrtParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – id types: integer, numeric string, 24-hex string, ObjectId and the string / ObjectId twins, for
 * referenced children (update by payload id, delete when left out) and for targets (upsert, removal, background
 * job).
 */

if (! function_exists('wrtSkipTransactionOnStandalone')) {
    /**
     * Transactions need a replica set: the transaction variants are skipped on a standalone server.
     */
    function wrtSkipTransactionOnStandalone(bool $transaction): void
    {
        $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
        if ($transaction && ! isset($hello['setName'])) {
            test()->markTestSkipped('Transactions need a replica set.');
        }
    }
}

/**
 * @return array<string, mixed>|null
 */
function wrtMatrixRaw(string $collection, mixed $id): ?array
{
    $document = DB::connection('mongodb')->getCollection($collection)
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return is_array($document) ? $document : null;
}

beforeEach(function () {
    foreach (['wrt_parents', 'wrt_children', 'wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    WrtParent::$childrenScope = null;
});

afterEach(function () {
    WrtTarget::$scope = null;
});

dataset('wrt child ids', [
    'ObjectId' => [fn () => new ObjectId, fn ($id) => (string) $id],
    '24-hex string' => [fn () => (string) new ObjectId, fn ($id) => $id],
    'integer' => [fn () => 7, fn ($id) => (string) $id],
    'negative integer' => [fn () => -42, fn ($id) => (string) $id],
    'numeric string' => [fn () => '8', fn ($id) => $id],
    'plain string' => [fn () => 'child-a', fn ($id) => $id],
]);

it('updates and deletes referenced children by their stored id type', function (Closure $makeId, Closure $payloadId, bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'children' => '[]', 'single' => '[]']);
    $kept = $makeId();
    $left = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([
        ['_id' => $kept, 'title' => 'kept', 'rank' => 1, 'wrt_parent_id' => $parent->id],
        ['_id' => $left, 'title' => 'left', 'rank' => 2, 'wrt_parent_id' => $parent->id],
    ]);

    WrtParent::find($parent->id)->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['id' => $payloadId($kept), 'title' => 'kept v2', 'rank' => 1],
    ])], ['transaction' => $transaction]);

    expect(wrtMatrixRaw('wrt_children', $kept)['title'])->toBe('kept v2')
        ->and(wrtMatrixRaw('wrt_children', $left))->toBeNull();

    WrtParent::find($parent->id)->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => '[]'], ['transaction' => $transaction]);

    expect(wrtMatrixRaw('wrt_children', $kept))->toBeNull();
})->with('wrt child ids')->with(['no transaction' => [false], 'transaction' => [true]]);

it('updates the twin named by its stored type and leaves the other twin', function () {
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'children' => '[]', 'single' => '[]']);
    $hex = (string) new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([
        ['_id' => $hex, 'title' => 'string twin', 'rank' => 1, 'wrt_parent_id' => $parent->id],
        ['_id' => new ObjectId($hex), 'title' => 'ObjectId twin', 'rank' => 2, 'wrt_parent_id' => 'another parent'],
    ]);

    WrtParent::find($parent->id)->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['id' => $hex, 'title' => 'string twin v2', 'rank' => 1],
    ])]);

    expect(wrtMatrixRaw('wrt_children', $hex)['title'])->toBe('string twin v2')
        ->and(wrtMatrixRaw('wrt_children', new ObjectId($hex))['title'])->toBe('ObjectId twin');
});

dataset('wrt target ids', [
    'ObjectId' => [fn () => new ObjectId, fn ($id) => (string) $id],
    '24-hex string' => [fn () => (string) new ObjectId, fn ($id) => $id],
    'integer' => [fn () => 7, fn ($id) => $id],
    'numeric string' => [fn () => '8', fn ($id) => $id],
]);

it('writes and removes the copy on a target of every id type', function (Closure $makeId, Closure $refId, bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $id = $makeId();
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => []]);
    // the integer 7 and the string "7" are two documents
    if (is_int($id)) {
        DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => (string) $id, 'name' => 'other', 'sources' => []]);
    }

    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode([['ref_id' => $refId($id), 'name' => 'T']])]);
    expect(wrtMatrixRaw('wrt_targets', $id)['sources'])->toHaveCount(1);

    WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => '[]']);
    expect(wrtMatrixRaw('wrt_targets', $id)['sources'])->toBe([]);
    if (is_int($id)) {
        expect(wrtMatrixRaw('wrt_targets', (string) $id))->not->toHaveKey('updated_at');
    }
})->with('wrt target ids')->with(['synchronous' => [false], 'background' => [true]]);

it('removes the copy from the selected twin only, never from the other twin', function (?Closure $scope, bool $background) {
    WrtTarget::$scope = $scope;
    $hex = (string) new ObjectId;
    $other = (string) new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $hex, 'name' => 'A', 'sources' => []]);
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => new ObjectId($hex), 'name' => 'B', 'sources' => []]);
    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode([['ref_id' => $hex, 'name' => 'A']])]);
    // B holds a copy of the same source (written by another client): the update via A must not touch it
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => new ObjectId($hex)], ['$set' => ['sources' => [['ref_id' => $source->id, 'name' => 'kept']]]]);
    $b = wrtMatrixRaw('wrt_targets', new ObjectId($hex));
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'S2', 'main' => '[]', 'targets' => json_encode([['ref_id' => $other, 'name' => 'O']])]);
    expect(wrtMatrixRaw('wrt_targets', $hex)['sources'])->toBe([])
        ->and(wrtMatrixRaw('wrt_targets', new ObjectId($hex)))->toEqual($b);

    WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'S3', 'main' => '[]', 'targets' => json_encode([['ref_id' => $hex, 'name' => 'A']])]);
    WrtSource::find($source->id)->destroyWithSync();
    expect(wrtMatrixRaw('wrt_targets', $hex)['sources'])->toBe([])
        ->and(wrtMatrixRaw('wrt_targets', new ObjectId($hex)))->toEqual($b);
})->with([
    'natural order' => [null],
    'scope sorting _id desc' => [fn ($query) => $query->orderBy('_id', 'desc')],
])->with(['synchronous' => [false], 'background' => [true]]);

it('writes the selected twin only when SyncTargetJob runs', function () {
    $hex = (string) new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => new ObjectId($hex), 'name' => 'B', 'sources' => []]);
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $hex, 'name' => 'A', 'sources' => []]);
    $source = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_sources')->insertOne(['_id' => $source, 'name' => 'S', 'targets' => [['ref_id' => $hex, 'name' => 'A']]]);
    $source = WrtSource::find((string) $source);
    $b = wrtMatrixRaw('wrt_targets', new ObjectId($hex));

    (new SyncTargetJob(WrtSource::class, (string) $source->id, 'targets', (new WrtSource)->getMongoRelation()['targets'], [$hex]))->handle();

    expect(wrtMatrixRaw('wrt_targets', $hex)['sources'])->toHaveCount(1)
        ->and(wrtMatrixRaw('wrt_targets', new ObjectId($hex)))->toEqual($b);

    (new SyncTargetJob(WrtSource::class, (string) $source->id, 'targets', (new WrtSource)->getMongoRelation()['targets'], [], [$hex]))->handle();
    DB::connection('mongodb')->getCollection('wrt_sources')->updateOne(['_id' => new ObjectId($source->id)], ['$set' => ['targets' => []]]);
    (new SyncTargetJob(WrtSource::class, (string) $source->id, 'targets', (new WrtSource)->getMongoRelation()['targets'], [], [$hex]))->handle();

    expect(wrtMatrixRaw('wrt_targets', $hex)['sources'])->toBe([])
        ->and(wrtMatrixRaw('wrt_targets', new ObjectId($hex)))->toEqual($b);
});
