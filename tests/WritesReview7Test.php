<?php

use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlanner;
use Tests\Models\WrtChild;
use Tests\Models\WrtParent;

/*
 * "Writes" – seventh review of the integrated diff: the preflight read of the children a payload names is chunked,
 * each id expanded to its stored forms once (P2).
 */

/**
 * The find commands on wrt_children sent while $operation runs, as their `_id $in` lists.
 *
 * @return list<list<mixed>>
 */
function wrtRev7ChildFinds(callable $operation): array
{
    $connection = DB::connection('mongodb');
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    try {
        $operation();
    } finally {
        $connection->disableQueryLog();
    }
    $finds = [];
    foreach ($connection->getQueryLog() as $entry) {
        $command = json_decode($entry['query'], true);
        if (($command['find'] ?? null) === 'wrt_children') {
            $finds[] = wrtRev7InList($command['filter'] ?? []);
        }
    }
    $connection->flushQueryLog();

    return $finds;
}

/**
 * The values of the `_id $in` condition of a filter, at any depth.
 *
 * @return list<mixed>
 */
function wrtRev7InList(mixed $filter): array
{
    if (! is_array($filter)) {
        return [];
    }
    if (isset($filter['_id']['$in'])) {
        return $filter['_id']['$in'];
    }
    foreach ($filter as $value) {
        $found = wrtRev7InList($value);
        if ($found !== []) {
            return $found;
        }
    }

    return [];
}

/**
 * A stored parent with $count children, and the payload documents naming them all.
 *
 * @return array{WrtParent, list<object>}
 */
function wrtRev7Parent(int $count): array
{
    $parent = new WrtParent;
    $parent->setRawAttributes(['_id' => new ObjectId, 'name' => 'P'], true);
    $parent->exists = true;
    DB::connection('mongodb')->getCollection('wrt_parents')->insertOne(['_id' => new ObjectId($parent->getKey()), 'name' => 'P']);
    $children = array_map(fn ($i) => ['_id' => new ObjectId, 'title' => "c{$i}", 'rank' => $i, 'wrt_parent_id' => $parent->getKey()], range(1, $count));
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany($children);
    $documents = array_map(fn ($child) => (object) ['id' => (string) $child['_id'], 'title' => $child['title'].' v2', 'rank' => $child['rank']], $children);

    return [$parent, $documents];
}

beforeEach(function () {
    foreach (['wrt_parents', 'wrt_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtParent::$childrenScope = null;
    WrtChild::$scope = null;
});

it('reads the children a payload names in one query below the chunk size', function () {
    [$parent, $documents] = wrtRev7Parent(250);
    $relation = $parent->getMongoRelation()['children'];

    $finds = wrtRev7ChildFinds(fn () => expect(ReferencedWritePlanner::plan($parent, 'children', $relation, $documents, withDeletes: false)->updates)->toHaveCount(250));

    // one query, each id in its two stored forms once
    expect($finds)->toHaveCount(1)
        ->and($finds[0])->toHaveCount(500);
});

it('chunks the read of the children a payload names', function () {
    [$parent, $documents] = wrtRev7Parent(251);
    $relation = $parent->getMongoRelation()['children'];

    $finds = wrtRev7ChildFinds(fn () => expect(ReferencedWritePlanner::plan($parent, 'children', $relation, $documents, withDeletes: false)->updates)->toHaveCount(251));

    expect(array_map('count', $finds))->toBe([500, 2]);
});

it('names a child by every form of its id once, with duplicates in the payload', function () {
    [$parent, $documents] = wrtRev7Parent(1);
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([
        ['_id' => 7, 'title' => 'int', 'rank' => 7, 'wrt_parent_id' => $parent->getKey()],
        ['_id' => 'plain', 'title' => 'plain', 'rank' => 8, 'wrt_parent_id' => $parent->getKey()],
    ]);
    $relation = $parent->getMongoRelation()['children'];
    $named = [...$documents, (object) ['id' => '7', 'title' => 'int', 'rank' => 7], (object) ['id' => 'plain', 'title' => 'plain', 'rank' => 8]];

    $finds = wrtRev7ChildFinds(fn () => expect(ReferencedWritePlanner::plan($parent, 'children', $relation, $named, withDeletes: false)->updates)->toHaveCount(3));

    // the ObjectId string in both forms, "7" as the string and the integer, "plain" once
    expect($finds)->toHaveCount(1)
        ->and($finds[0])->toHaveCount(5);
});
