<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use Tests\Models\StlSoftSource;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * B2: the synchronous path and the background (queue) path must leave the same raw documents, on both sides of the
 * relation, for every lifecycle step. Up to 4.1 the synchronous path never removed the source from an EmbedsOne
 * target (moves, null, destroyWithSync()), while the job always did (CHANGELOG 4.0 / 4.1 "Known issues"). That 3.x
 * behaviour stays the default; the clean_embeds_one_targets option gives the synchronous path the behaviour of the
 * job.
 */

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'stl_soft_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

/**
 * @param  array<string, string>  $labels  hex id => label
 */
function parityLabel(mixed $refId, array $labels): ?string
{
    return $refId === null ? null : ($labels[(string) $refId] ?? 'unknown');
}

/**
 * The raw documents of both sides, ids replaced by labels: the targets (copies in the EmbedsMany 'sources' and the
 * EmbedsOne 'main_source'), the source (its references, or 'deleted' / 'trashed').
 *
 * @param  array<string, ObjectId>  $targets  label => id
 * @return array<string, mixed>
 */
function paritySnapshot(string $collection, ?string $sourceId, array $targets): array
{
    $db = DB::connection('mongodb');
    $labels = array_flip(array_map('strval', $targets));
    if ($sourceId !== null) {
        $labels[$sourceId] = 'S';
    }
    $typeMap = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];
    $snapshot = [];
    foreach ($targets as $label => $id) {
        $target = (array) $db->getCollection('wrt_targets')->findOne(['_id' => $id], $typeMap);
        $snapshot[$label] = [
            'sources' => array_map(fn (array $copy) => parityLabel($copy['ref_id'], $labels).':'.$copy['name'], $target['sources'] ?? []),
            'main_source' => isset($target['main_source']['ref_id']) ? parityLabel($target['main_source']['ref_id'], $labels).':'.$target['main_source']['name'] : null,
        ];
    }
    $source = $sourceId === null ? null : $db->getCollection($collection)->findOne(['_id' => new ObjectId($sourceId)], $typeMap);
    $snapshot['S'] = $source === null ? 'deleted' : [
        'name' => $source['name'],
        'targets' => array_map(fn (array $ref) => parityLabel($ref['ref_id'], $labels), $source['targets'] ?? []),
        'main' => parityLabel($source['main']['ref_id'] ?? null, $labels),
        'trashed' => isset($source['deleted_at']),
    ];

    return $snapshot;
}

/**
 * Run the lifecycle of a source on the synchronous or the background path and return the snapshot after each step.
 *
 * @param  class-string<MDModel>  $class
 * @return array<string, array<string, mixed>>
 */
function parityLifecycle(string $class, bool $background, bool $clean): array
{
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    config()->set('laravel-mongo-auto-sync.clean_embeds_one_targets', $clean);
    // the sync queue driver: each SyncTargetJob is serialised and run as soon as it is dispatched (after the commit)
    config()->set('queue.default', 'sync');
    $collection = (new $class)->getTable();
    $targets = [];
    foreach (['T1', 'T2'] as $label) {
        $targets[$label] = new ObjectId;
        DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $targets[$label], 'name' => $label]);
    }
    $payload = fn (string $name, ?string $target) => [
        'name' => $name,
        'targets' => json_encode($target === null ? [] : [['ref_id' => (string) $targets[$target], 'name' => $target]]),
        'main' => $target === null ? '[]' : json_encode([['ref_id' => (string) $targets[$target], 'name' => $target]]),
    ];
    $steps = [];
    $step = function (string $name, callable $operation) use (&$steps, &$source, $collection, $targets) {
        $operation();
        $steps[$name] = paritySnapshot($collection, $source?->getKey() === null ? null : (string) $source->getKey(), $targets);
    };
    $source = null;

    $step('create', function () use (&$source, $class, $payload) {
        $source = (new $class)->storeWithSync(new Request, $payload('v1', 'T1'));
    });
    $step('update', fn () => $class::findOrFail($source->id)->updateWithSync(new Request, ['name' => 'v2'], ['request_type' => 'partial']));
    $step('move', fn () => $class::findOrFail($source->id)->updateWithSync(new Request, $payload('v3', 'T2')));
    $step('null', fn () => $class::findOrFail($source->id)->updateWithSync(new Request, $payload('v4', null)));
    $step('back', fn () => $class::findOrFail($source->id)->updateWithSync(new Request, $payload('v5', 'T1')));
    $deleted = null;
    $step('delete', function () use (&$deleted, $class, $source) {
        $deleted = $class::findOrFail($source->id);
        $deleted->destroyWithSync();
    });
    $step('delete again', fn () => $deleted->destroyWithSync());

    return $steps;
}

/**
 * The expected snapshots when the source leaves the EmbedsOne targets on both paths.
 *
 * @return array<string, array<string, mixed>>
 */
function parityExpected(bool $soft): array
{
    $none = ['sources' => [], 'main_source' => null];
    $holds = fn (string $name) => ['sources' => ["S:{$name}"], 'main_source' => "S:{$name}"];
    $source = fn (string $name, ?string $target, bool $trashed = false) => ['name' => $name, 'targets' => $target === null ? [] : [$target], 'main' => $target, 'trashed' => $trashed];
    $deleted = $soft ? $source('v5', 'T1', true) : 'deleted';

    return [
        'create' => ['T1' => $holds('v1'), 'T2' => $none, 'S' => $source('v1', 'T1')],
        'update' => ['T1' => $holds('v2'), 'T2' => $none, 'S' => $source('v2', 'T1')],
        'move' => ['T1' => $none, 'T2' => $holds('v3'), 'S' => $source('v3', 'T2')],
        'null' => ['T1' => $none, 'T2' => $none, 'S' => $source('v4', null)],
        'back' => ['T1' => $holds('v5'), 'T2' => $none, 'S' => $source('v5', 'T1')],
        'delete' => ['T1' => $none, 'T2' => $none, 'S' => $deleted],
        'delete again' => ['T1' => $none, 'T2' => $none, 'S' => $deleted],
    ];
}

dataset('parity sources', ['hard delete' => WrtSource::class, 'SoftDeletes' => StlSoftSource::class]);

it('leaves the same documents on the synchronous and the background path with clean_embeds_one_targets', function (string $class) {
    $synchronous = parityLifecycle($class, background: false, clean: true);
    foreach (['wrt_targets', 'wrt_sources', 'stl_soft_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    $background = parityLifecycle($class, background: true, clean: true);

    expect($synchronous)->toBe(parityExpected($class === StlSoftSource::class))
        ->and($background)->toBe($synchronous);
})->with('parity sources');

it('keeps the 3.x behaviour of the synchronous path by default: the EmbedsOne copy stays', function (string $class) {
    $synchronous = parityLifecycle($class, background: false, clean: false);

    $expected = parityExpected($class === StlSoftSource::class);
    // the EmbedsOne copy is left where the source was: T1 after the move, T2 after the null (the copy of v3), T1 after
    // the delete (the copy of v5); the EmbedsMany copies are removed as on the background path
    $expected['move']['T1']['main_source'] = 'S:v2';
    $expected['null']['T1']['main_source'] = 'S:v2';
    $expected['null']['T2']['main_source'] = 'S:v3';
    $expected['back']['T2']['main_source'] = 'S:v3';
    foreach (['delete', 'delete again'] as $step) {
        $expected[$step]['T1']['main_source'] = 'S:v5';
        $expected[$step]['T2']['main_source'] = 'S:v3';
    }
    expect($synchronous)->toBe($expected);
})->with('parity sources');

it('does not change what the background path removes when the option is off', function () {
    expect(parityLifecycle(WrtSource::class, background: true, clean: false))->toBe(parityExpected(false));
});

it('cleans an EmbedsOne target through batchHandleSubTarget with clean_embeds_one_targets', function () {
    config()->set('laravel-mongo-auto-sync.clean_embeds_one_targets', true);
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T']);
    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'targets' => '[]', 'main' => json_encode([['ref_id' => (string) $target, 'name' => 'T']])]);

    $source->batchHandleSubTarget([(string) $target], WrtTarget::class, 'main_source', true, false);

    expect(DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $target])['main_source'])->toBeNull();
});
