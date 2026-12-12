<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\WrtChild;
use Tests\Models\WrtParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – item 5: round trips of the target sync and hydrations of the referenced planner on the ordinary path.
 */

/**
 * The commands sent while $operation runs, counted by "<command> <collection>" (find, insert, update, delete...).
 *
 * @return array<string, int>
 */
function wrtCountCommands(callable $operation): array
{
    $connection = DB::connection('mongodb');
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    try {
        $operation();
    } finally {
        $connection->disableQueryLog();
    }
    $counts = [];
    foreach ($connection->getQueryLog() as $entry) {
        $command = json_decode($entry['query'], true);
        $name = array_key_first($command);
        // the collection a command runs on: its first value, or the filtered name of listCollections (the default
        // collation of a target collection, read once per process)
        $collection = is_string($command[$name]) ? $command[$name] : ($command['filter']['name'] ?? '');
        $key = $name.' '.$collection;
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    $connection->flushQueryLog();
    ksort($counts);

    return $counts;
}

/**
 * @return list<string>
 */
function wrtCountTargets(int $count): array
{
    $ids = [];
    foreach (range(1, $count) as $i) {
        $id = new ObjectId;
        DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => "T{$i}", 'sources' => []]);
        $ids[] = (string) $id;
    }

    return $ids;
}

/**
 * @param  list<string>  $targets
 * @return array<string, string>
 */
function wrtCountPayload(array $targets, ?string $main): array
{
    return [
        'name' => 'S',
        'main' => $main === null ? '[]' : json_encode([['ref_id' => $main, 'name' => 'M']]),
        'targets' => json_encode(array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $targets)),
    ];
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'wrt_parents', 'wrt_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    WrtParent::$childrenScope = null;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

afterEach(function () {
    WrtTarget::$scope = null;
});

it('reads and writes the targets of a relation in one round trip each, whatever their number', function (int $count) {
    $targets = wrtCountTargets($count);

    $counts = wrtCountCommands(fn () => (new WrtSource)->storeWithSync(new Request, wrtCountPayload($targets, $targets[0])));

    // one lookup and one update per relation (EmbedsMany 'targets', EmbedsOne 'main'), the insert, the read of the
    // revision the insert wrote (the stamp of the copies), the fresh() read; the default collation of wrt_targets is
    // read once per process (the next write reads it from the cache)
    expect($counts)->toBe([
        'find wrt_sources' => 2,
        'find wrt_targets' => 2,
        'insert wrt_sources' => 1,
        'listCollections wrt_targets' => 1,
        'update wrt_targets' => 2,
    ]);
    foreach ($targets as $target) {
        expect(WrtTarget::find($target)->sources)->toHaveCount(1);
    }
})->with([1, 3, 10]);

it('cleans the targets an update leaves with one lookup and one update', function () {
    [$t1, $t2, $t3, $t4] = wrtCountTargets(4);
    $source = (new WrtSource)->storeWithSync(new Request, wrtCountPayload([$t1, $t2, $t3], null));
    $source = WrtSource::find($source->id);

    $counts = wrtCountCommands(fn () => $source->updateWithSync(new Request, wrtCountPayload([$t2, $t4], null)));

    // EmbedsMany: lookup of the targets to upsert, of the targets to clean, one $pull, one upsert; the update, the
    // read of its revision; fresh()
    expect($counts)->toBe([
        'find wrt_sources' => 2,
        'find wrt_targets' => 2,
        'update wrt_sources' => 1,
        'update wrt_targets' => 2,
    ])
        ->and(WrtTarget::find($t1)->sources)->toHaveCount(0)
        ->and(WrtTarget::find($t3)->sources)->toHaveCount(0)
        ->and(WrtTarget::find($t2)->sources)->toHaveCount(1)
        ->and(WrtTarget::find($t4)->sources)->toHaveCount(1);
});

it('looks the targets up one by one when the target scope selects a window', function () {
    WrtTarget::$scope = fn ($query) => $query->orderBy('name')->limit(50);
    $targets = wrtCountTargets(3);

    $counts = wrtCountCommands(fn () => (new WrtSource)->storeWithSync(new Request, wrtCountPayload($targets, null)));

    expect($counts)->toBe([
        'find wrt_sources' => 2,
        'find wrt_targets' => 3,
        'insert wrt_sources' => 1,
        'update wrt_targets' => 1,
    ]);
    foreach ($targets as $target) {
        expect(WrtTarget::find($target)->sources)->toHaveCount(1);
    }
});

it('runs SyncTargetJob with one read of the targets and one update per kind of write', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    [$t1, $t2, $t3] = wrtCountTargets(3);
    $source = (new WrtSource)->storeWithSync(new Request, wrtCountPayload([$t1, $t2], null));
    $source = WrtSource::find($source->id);

    $counts = wrtCountCommands(fn () => $source->updateWithSync(new Request, wrtCountPayload([$t2, $t3], null)));

    // the update, fresh(); the job: the source, the targets, one $pull, one upsert
    expect($counts)->toBe([
        'find wrt_sources' => 2,
        'find wrt_targets' => 1,
        'update wrt_sources' => 1,
        'update wrt_targets' => 2,
    ])
        ->and(WrtTarget::find($t1)->sources)->toHaveCount(0)
        ->and(WrtTarget::find($t3)->sources)->toHaveCount(1);
});

it('reads only the children the payload names in the preflight', function () {
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode(array_map(fn ($i) => ['title' => "c{$i}", 'rank' => $i], range(1, 6)))]);
    $c1 = WrtChild::where('title', 'c1')->first();
    $parent = WrtParent::find($parent->id);
    $hydrated = 0;
    WrtChild::retrieved(function () use (&$hydrated) {
        $hydrated++;
    });

    $counts = wrtCountCommands(fn () => $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => $c1->id, 'title' => 'c1 v2', 'rank' => 1]])]));

    // preflight: c1 only; write: the 6 children (5 to delete); fresh() of c1 (at 6088a1d: 13 hydrations, the preflight read the 6 children)
    expect($hydrated)->toBe(1 + 6 + 1)
        ->and(WrtChild::query()->pluck('title')->all())->toBe(['c1 v2'])
        // preflight 'children' + 'single'; write 'children' + 'single'; the ownership check of each of the 6 writes;
        // fresh() of the updated child
        ->and($counts['find wrt_children'])->toBe(2 + 2 + 6 + 1);
});

it('reads no child in the preflight when the payload only creates children', function () {
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode(array_map(fn ($i) => ['title' => "c{$i}", 'rank' => $i], range(1, 4)))]);
    $parent = WrtParent::find($parent->id);
    $hydrated = 0;
    WrtChild::retrieved(function () use (&$hydrated) {
        $hydrated++;
    });

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['title' => 'new', 'rank' => 9]])]);

    // the write reads the 4 children it deletes, the new child's fresh() (at 6088a1d: 9, the preflight read the 4 children too)
    expect($hydrated)->toBe(4 + 1)
        ->and(WrtChild::query()->pluck('title')->all())->toBe(['new']);
});
