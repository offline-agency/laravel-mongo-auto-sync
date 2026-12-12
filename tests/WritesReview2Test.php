<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Tests\Models\WrtChild;
use Tests\Models\WrtParent;
use Tests\Models\WrtTarget;

/*
 * "Writes" – second review of the integrated diff: constrained child writes name the child exactly under a
 * case-insensitive collation (P1), paging set through options() or the child's global scopes does not reach the
 * exact-key checks (P2), the batched target lookup indexes its candidates (P2).
 */

function wrtRev2Child(array $values): mixed
{
    $values['_id'] ??= new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_children')->insertOne($values);

    return $values['_id'];
}

/**
 * @return array<string, string> title by stored _id
 */
function wrtRev2Titles(): array
{
    $titles = [];
    foreach (DB::connection('mongodb')->getCollection('wrt_children')->find([], ['sort' => ['_id' => 1]]) as $child) {
        $titles[(string) $child['_id']] = $child['title'];
    }

    return $titles;
}

function wrtRev2Parent(): WrtParent
{
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'children' => '[]', 'single' => '[]']);

    return WrtParent::find($parent->id);
}

function wrtRev2Collated(): void
{
    WrtParent::$childrenScope = fn ($relation) => $relation->getQuery()->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
}

beforeEach(function () {
    foreach (['wrt_parents', 'wrt_children', 'wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtParent::$childrenScope = null;
    WrtParent::$singleScope = null;
    WrtChild::$scope = null;
    WrtTarget::$scope = null;
});

afterEach(function () {
    WrtParent::$childrenScope = null;
    WrtParent::$singleScope = null;
    WrtChild::$scope = null;
    WrtTarget::$scope = null;
});

// P1 ------------------------------------------------------------------------------------------------------------

it('updates only the named child when a case-insensitive collation matches another id', function (string $lower, string $upper) {
    wrtRev2Collated();
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => $lower, 'title' => 'lower', 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => $upper, 'title' => 'upper', 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['id' => $upper, 'title' => 'upper v2', 'rank' => 2],
        ['id' => $lower, 'title' => 'lower', 'rank' => 1],
    ])]);

    expect(wrtRev2Titles())->toBe([$upper => 'upper v2', $lower => 'lower']);
})->with([
    'plain strings' => ['alpha', 'ALPHA'],
    '24-hex strings' => ['abcdefabcdefabcdefabcdef', 'ABCDEFABCDEFABCDEFABCDEF'],
]);

it('deletes only the left-out child when a case-insensitive collation matches another id', function () {
    wrtRev2Collated();
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => 'alpha', 'title' => 'lower', 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'ALPHA', 'title' => 'upper', 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => 'alpha', 'title' => 'lower', 'rank' => 1]])]);

    expect(wrtRev2Titles())->toBe(['alpha' => 'lower']);
});

it('reports a child that changed owner even when a collation matches a child of the parent with another case', function () {
    wrtRev2Collated();
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => 'alpha', 'title' => 'lower', 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'ALPHA', 'title' => 'upper', 'wrt_parent_id' => $parent->id]);
    // ALPHA moves to another parent after its ownership check, right before its write: the write must miss (a
    // conflict), not fall back on alpha, which the collation matches and the parent still owns
    WrtChild::saving(function (WrtChild $child) {
        if ((string) $child->getKey() === 'ALPHA') {
            DB::connection('mongodb')->getCollection('wrt_children')->updateOne(['_id' => 'ALPHA'], ['$set' => ['wrt_parent_id' => 'other']]);
        }
    });

    expect(fn () => $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['id' => 'ALPHA', 'title' => 'upper v2', 'rank' => 2],
        ['id' => 'alpha', 'title' => 'lower', 'rank' => 1],
    ])]))->toThrow(ReferencedConflictException::class);

    expect(wrtRev2Titles())->toBe(['ALPHA' => 'upper', 'alpha' => 'lower'])
        ->and(DB::connection('mongodb')->getCollection('wrt_children')->findOne(['_id' => 'alpha'])['wrt_parent_id'])->toBe($parent->id);
});

it('deletes only its own children on destroyWithSync under a case-insensitive collation', function () {
    wrtRev2Collated();
    $parent = wrtRev2Parent();
    $other = wrtRev2Parent();
    wrtRev2Child(['_id' => 'alpha', 'title' => 'mine', 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'ALPHA', 'title' => 'other', 'wrt_parent_id' => $other->id]);

    $parent->destroyWithSync();

    expect(wrtRev2Titles())->toBe(['ALPHA' => 'other']);
});

// P2 paging -----------------------------------------------------------------------------------------------------

it('writes and deletes the children of a relation paged through options()', function (Closure $scope) {
    WrtParent::$childrenScope = $scope;
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => 'c1', 'title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'c2', 'title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'c3', 'title' => 'c3', 'rank' => 3, 'wrt_parent_id' => $parent->id]);

    // the window (skip 1, sorted by rank) holds c2 and c3: c2 updated, c3 deleted, c1 outside the window kept
    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => 'c2', 'title' => 'c2 v2', 'rank' => 2]])]);

    expect(wrtRev2Titles())->toBe(['c1' => 'c1', 'c2' => 'c2 v2']);
})->with([
    'skip option' => [fn ($relation) => $relation->getQuery()->getQuery()->options(['skip' => 1, 'sort' => ['rank' => 1]])],
    'builder sort, skip option' => [fn ($relation) => $relation->orderBy('rank')->getQuery()->getQuery()->options(['skip' => 1])],
]);

it('rejects the id of a child outside a window set through options()', function () {
    WrtParent::$childrenScope = fn ($relation) => $relation->getQuery()->getQuery()->options(['skip' => 1, 'sort' => ['rank' => 1]]);
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => 'c1', 'title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'c2', 'title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);

    expect(fn () => $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => 'c1', 'title' => 'c1 v2', 'rank' => 1]])]))
        ->toThrow(InvalidRequestException::class, "Referenced document not found in relationship 'children'.");

    expect(wrtRev2Titles())->toBe(['c1' => 'c1', 'c2' => 'c2']);
});

it('writes the children of a relation paged by the child global scope', function () {
    WrtChild::$scope = fn ($query) => $query->orderBy('rank')->skip(1);
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => 'c1', 'title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'c2', 'title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);
    wrtRev2Child(['_id' => 'c3', 'title' => 'c3', 'rank' => 3, 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => 'c2', 'title' => 'c2 v2', 'rank' => 2]])]);

    expect(wrtRev2Titles())->toBe(['c1' => 'c1', 'c2' => 'c2 v2']);
});

it('checks the HasOne cardinality on the window set through options()', function () {
    WrtParent::$singleScope = fn ($relation) => $relation->getQuery()->getQuery()->options(['limit' => 1, 'sort' => ['rank' => 1]]);
    $parent = wrtRev2Parent();
    wrtRev2Child(['_id' => 's1', 'title' => 's1', 'rank' => 1, 'wrt_single_id' => $parent->id]);
    wrtRev2Child(['_id' => 's2', 'title' => 's2', 'rank' => 2, 'wrt_single_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'children' => '[]', 'single' => json_encode([['id' => 's1', 'title' => 's1 v2', 'rank' => 1]])]);

    expect(wrtRev2Titles())->toBe(['s1' => 's1 v2', 's2' => 's2']);
});

// P2 index ------------------------------------------------------------------------------------------------------

it('selects the targets of a large batch in linear time', function () {
    $ids = array_map(fn () => new ObjectId, range(1, 4000));
    DB::connection('mongodb')->getCollection('wrt_targets')->insertMany(array_map(fn ($id) => ['_id' => $id, 'name' => 'T'], $ids));
    $refs = array_map('strval', $ids);
    $model = new WrtTarget;

    $started = microtime(true);
    $found = TargetWriter::find($model, $refs);
    $elapsed = microtime(true) - $started;

    // indexed: about 0.2 s here (with coverage on); scanning every candidate for every id (16 million checks) took
    // over 20 s
    expect($found)->toHaveCount(4000)
        ->and($elapsed)->toBeLessThan(5.0);
});

it('keeps the twin selection of the indexed lookup', function () {
    $hex = (string) new ObjectId;
    $upper = strtoupper((string) new ObjectId);
    DB::connection('mongodb')->getCollection('wrt_targets')->insertMany([
        ['_id' => new ObjectId($hex), 'name' => 'oid'],
        ['_id' => $hex, 'name' => 'string'],
        ['_id' => new ObjectId(strtolower($upper)), 'name' => 'upper oid'],
        ['_id' => 7, 'name' => 'int'],
        ['_id' => '7', 'name' => 'numeric string'],
    ]);

    $found = TargetWriter::find(new WrtTarget, [$hex, new ObjectId($hex), $upper, 7, '7', 'missing']);

    expect(array_map(fn ($target) => $target->getAttributes()['name'], $found))->toBe([
        'string:'.$hex => 'string',
        'string:'.strtolower($upper) === 'string:'.$upper ? 'x' : 'string:'.$upper => 'upper oid',
        'int:7' => 'int',
        'string:7' => 'numeric string',
    ]);
});
