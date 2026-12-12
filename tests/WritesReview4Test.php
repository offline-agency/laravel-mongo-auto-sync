<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use Tests\Models\WrtChild;
use Tests\Models\WrtParent;
use Tests\Models\WrtSoftParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – fourth review of the integrated diff: forceDelete() with filter options bypasses the global scopes as
 * Eloquent's forceDelete() does; the after-query callbacks a global scope registers on the Eloquent builder are
 * ignored by the child reads of the planner and by the target lookup, as Eloquent's own reads ignore them.
 */

/**
 * @return list<string>
 */
function wrtRev4Names(string $collection, string $field = 'name'): array
{
    return array_map(fn ($document) => $document[$field], DB::connection('mongodb')->getCollection($collection)
        ->find([], ['sort' => [$field => 1]])->toArray());
}

beforeEach(function () {
    foreach (['wrt_soft_parents', 'wrt_children', 'wrt_parents', 'wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtChild::$scope = null;
    WrtTarget::$scope = null;
    WrtParent::$childrenScope = null;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

afterEach(function () {
    WrtChild::$scope = null;
    WrtTarget::$scope = null;
});

// P2-1 ----------------------------------------------------------------------------------------------------------

it('force deletes a soft-deleted document as Eloquent does, with or without filter options', function (array $options, string $name) {
    DB::connection('mongodb')->getCollection('wrt_soft_parents')->insertMany([
        ['name' => 'P', 'deleted_at' => new UTCDateTime],
        ['name' => 'Q'],
    ]);
    $query = WrtSoftParent::query()->where('name', $name);

    ($options === [] ? $query : $query->withFilterOptions($options))->forceDelete();

    expect(wrtRev4Names('wrt_soft_parents'))->toBe(['Q']);
})->with([
    'plain (reference)' => [[], 'P'],
    'collation' => [['collation' => ['locale' => 'en', 'strength' => 2]], 'p'],
]);

// P2-2 ----------------------------------------------------------------------------------------------------------

it('reads every child of the relation when the child scope registers an after-query callback', function () {
    WrtChild::$scope = fn (EloquentBuilder $query) => $query->afterQuery(fn ($models) => $models->take(1));
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['title' => 'a', 'rank' => 1], ['title' => 'b', 'rank' => 2],
    ])]);
    $parent = WrtParent::find($parent->id);
    // Eloquent's own read ignores a callback a global scope adds: the relation holds both children
    expect($parent->children()->get())->toHaveCount(2);

    $parent->destroyWithSync();

    expect(wrtRev4Names('wrt_children', 'title'))->toBe([]);
});

it('updates and deletes the children of a relation whose child scope registers an after-query callback', function () {
    WrtChild::$scope = fn (EloquentBuilder $query) => $query->afterQuery(fn ($models) => $models->take(1));
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['title' => 'a', 'rank' => 1], ['title' => 'b', 'rank' => 2], ['title' => 'c', 'rank' => 3],
    ])]);
    $parent = WrtParent::find($parent->id);
    $b = WrtChild::query()->where('title', 'b')->first();

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => $b->id, 'title' => 'b v2', 'rank' => 2]])]);

    expect(wrtRev4Names('wrt_children', 'title'))->toBe(['b v2']);
});

// P2-3 ----------------------------------------------------------------------------------------------------------

it('writes a target whose scope registers an after-query callback that drops results', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->afterQuery(fn ($models) => $models->filter(fn () => false));
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T', 'sources' => []]);
    // Eloquent's own read ignores a callback a global scope adds
    expect(WrtTarget::find((string) $target))->not->toBeNull();

    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode([['ref_id' => (string) $target, 'name' => 'T']])]);

    $copies = DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $target])['sources'];
    expect(array_map(fn ($copy) => $copy['ref_id'], iterator_to_array($copies)))->toBe([$source->id]);
})->with(['sync' => false, 'background' => true]);

it('scopes a query once and keeps only the caller after-query callbacks', function () {
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->where('name', 'T')->afterQuery(fn ($models) => $models->take(0));
    $caller = WrtTarget::query()->afterQuery(fn ($models) => $models);

    $scoped = SyncHelper::scopedOnce($caller);

    $callbacks = (new ReflectionProperty(EloquentBuilder::class, 'afterQueryCallbacks'))->getValue($scoped);
    expect($scoped)->not->toBe($caller)
        ->and($scoped->getQuery()->wheres)->toHaveCount(1)
        ->and($callbacks)->toHaveCount(1)
        ->and($scoped->removedScopes())->not->toBe([])
        ->and((new ReflectionProperty(EloquentBuilder::class, 'afterQueryCallbacks'))->getValue($caller))->toHaveCount(1)
        ->and($caller->getQuery()->wheres)->toBe([]);
});
