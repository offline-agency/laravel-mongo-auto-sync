<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – item 1: every atomic write of a mini model on a target filters by the stored _id of the target that
 * was selected, never by both stored forms of the id. Target A has the 24-hex string _id, its twin B the ObjectId
 * of the same digits.
 */

/**
 * @return array<string, mixed>
 */
function wrtRawTarget(mixed $id): array
{
    return (array) DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

function wrtSourcePayload(string $targetId, string $name = 'S'): array
{
    return [
        'name' => $name,
        'targets' => json_encode([['ref_id' => $targetId, 'name' => 'A']]),
        'main' => json_encode([['ref_id' => $targetId, 'name' => 'A']]),
    ];
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    $this->hex = (string) new ObjectId;
    // A first: the natural order and an ascending _id order select it
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $this->hex, 'name' => 'A', 'sources' => []]);
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => new ObjectId($this->hex), 'name' => 'B', 'sources' => [], 'main_source' => ['ref_id' => 'other', 'name' => 'other']]);
});

afterEach(function () {
    WrtTarget::$scope = null;
});

dataset('wrt target order', [
    'natural order' => [null],
    'scope sorting _id desc' => [fn ($query) => $query->orderBy('_id', 'desc')],
]);

it('writes the copy on the string-hex target only, never on its ObjectId twin', function (?Closure $scope, bool $background) {
    WrtTarget::$scope = $scope;
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $b = wrtRawTarget(new ObjectId($this->hex));

    $source = (new WrtSource)->storeWithSync(new Request, wrtSourcePayload($this->hex));

    expect(wrtRawTarget($this->hex)['sources'])->toHaveCount(1)
        ->and(wrtRawTarget($this->hex)['sources'][0]['ref_id'])->toBe($source->id)
        ->and(wrtRawTarget($this->hex)['main_source']['ref_id'])->toBe($source->id)
        ->and(wrtRawTarget(new ObjectId($this->hex)))->toEqual($b);
})->with('wrt target order')->with(['synchronous' => [false], 'background' => [true]]);
