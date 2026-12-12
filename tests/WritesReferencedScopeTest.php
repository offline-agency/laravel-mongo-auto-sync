<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;
use Tests\Models\WrtChild;
use Tests\Models\WrtMiniSource;
use Tests\Models\WrtMiniTarget;
use Tests\Models\WrtParent;
use Tests\Models\WrtScopedChild;
use Tests\Models\WrtSoftParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – item 4: the children of a referenced relationship are the documents the declared relation returns,
 * with its whole query shape (sort, limit, skip, collation, $expr + let) and the child's global scopes.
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

function wrtRefInsertChild(array $values): mixed
{
    $values['_id'] ??= new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_children')->insertOne($values);

    return $values['_id'];
}

/**
 * @return list<string>
 */
function wrtRefTitles(): array
{
    return WrtChild::query()->withoutGlobalScopes()->orderBy('title')->pluck('title')->all();
}

function wrtRefParent(): WrtParent
{
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'children' => '[]', 'single' => '[]']);

    return WrtParent::find($parent->id);
}

beforeEach(function () {
    foreach (['wrt_parents', 'wrt_children', 'wrt_soft_parents', 'wrt_scoped_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtParent::$childrenScope = null;
    WrtParent::$singleScope = null;
    WrtChild::$scope = null;
});

afterEach(function () {
    WrtParent::$childrenScope = null;
    WrtParent::$singleScope = null;
    WrtChild::$scope = null;
});

it('deletes only the left-out children the limited relation holds', function (bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    WrtParent::$childrenScope = fn ($relation) => $relation->orderBy('rank')->limit(2);
    $parent = wrtRefParent();
    $c1 = wrtRefInsertChild(['title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c3', 'rank' => 3, 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => (string) $c1, 'title' => 'c1 v2', 'rank' => 1]])], ['transaction' => $transaction]);

    expect(wrtRefTitles())->toBe(['c1 v2', 'c3']);
})->with(['no transaction' => [false], 'transaction' => [true]]);

it('rejects the id of a child the limited relation does not hold', function () {
    WrtParent::$childrenScope = fn ($relation) => $relation->orderBy('rank')->limit(2);
    $parent = wrtRefParent();
    wrtRefInsertChild(['title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);
    $c3 = wrtRefInsertChild(['title' => 'c3', 'rank' => 3, 'wrt_parent_id' => $parent->id]);

    expect(fn () => $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => (string) $c3, 'title' => 'c3 v2', 'rank' => 3]])]))
        ->toThrow(InvalidRequestException::class, "Referenced document not found in relationship 'children'.");
    expect(wrtRefTitles())->toBe(['c1', 'c2', 'c3']);
});

it('deletes only the left-out children of the skipped relation window', function () {
    WrtParent::$childrenScope = fn ($relation) => $relation->orderBy('rank')->skip(1)->limit(5);
    $parent = wrtRefParent();
    wrtRefInsertChild(['title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    $c2 = wrtRefInsertChild(['title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c3', 'rank' => 3, 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => (string) $c2, 'title' => 'c2', 'rank' => 2]])]);

    expect(wrtRefTitles())->toBe(['c1', 'c2']);
});

it('does not report a HasOne conflict for duplicates outside the limited relation', function () {
    WrtParent::$singleScope = fn ($relation) => $relation->orderBy('rank')->limit(1);
    $parent = wrtRefParent();
    $o1 = wrtRefInsertChild(['title' => 'o1', 'rank' => 1, 'wrt_single_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'o2', 'rank' => 2, 'wrt_single_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'children' => '[]', 'single' => json_encode([['id' => (string) $o1, 'title' => 'o1 v2', 'rank' => 1]])]);

    expect(wrtRefTitles())->toBe(['o1 v2', 'o2']);
});

it('finds a child stored with a negative integer id', function () {
    $parent = wrtRefParent();
    wrtRefInsertChild(['_id' => -42, 'title' => 'neg', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['_id' => 7, 'title' => 'pos', 'rank' => 2, 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => '-42', 'title' => 'neg v2', 'rank' => 1]])]);

    expect(wrtRefTitles())->toBe(['neg v2']);
});

it('writes and deletes the children of a relation with $expr and let options', function (bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    WrtParent::$childrenScope = function ($relation) {
        $relation->whereRaw(['$expr' => ['$eq' => ['$kind', '$$kind']]]);
        $relation->getQuery()->getQuery()->options(['let' => ['kind' => 'book']]);
    };
    $parent = wrtRefParent();
    $c1 = wrtRefInsertChild(['title' => 'c1', 'rank' => 1, 'kind' => 'book', 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c2', 'rank' => 2, 'kind' => 'book', 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c3', 'rank' => 3, 'kind' => 'film', 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => (string) $c1, 'title' => 'c1 v2', 'rank' => 1]])], ['transaction' => $transaction]);
    expect(wrtRefTitles())->toBe(['c1 v2', 'c3']);

    WrtParent::find($parent->id)->destroyWithSync(true, ['transaction' => $transaction]);
    expect(wrtRefTitles())->toBe(['c3'])
        ->and(WrtParent::find($parent->id))->toBeNull();
})->with(['no transaction' => [false], 'transaction' => [true]]);

it('writes the children of a relation with a collation', function () {
    WrtParent::$childrenScope = function ($relation) {
        $relation->where('kind', 'book');
        $relation->getQuery()->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
    };
    $parent = wrtRefParent();
    $c1 = wrtRefInsertChild(['title' => 'c1', 'rank' => 1, 'kind' => 'BOOK', 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c2', 'rank' => 2, 'kind' => 'Book', 'wrt_parent_id' => $parent->id]);

    $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([['id' => (string) $c1, 'title' => 'c1 v2', 'rank' => 1]])]);

    expect(wrtRefTitles())->toBe(['c1 v2']);
});

it('deletes the children of a soft-deleted parent whose scope requires the parent', function (bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    $parent = (new WrtSoftParent)->storeWithSync(new Request, ['name' => 'P', 'children' => json_encode([['title' => 'a'], ['title' => 'b']])]);
    expect(WrtScopedChild::query()->count())->toBe(2);

    WrtSoftParent::find($parent->id)->destroyWithSync(true, ['transaction' => $transaction]);

    expect(WrtSoftParent::withTrashed()->find($parent->id)->trashed())->toBeTrue()
        ->and(WrtScopedChild::query()->withoutGlobalScopes()->count())->toBe(0);
})->with(['no transaction' => [false], 'transaction' => [true]]);

it('keeps the children of a parent whose child scope uses whereHas', function () {
    $parent = (new WrtSoftParent)->storeWithSync(new Request, ['name' => 'P', 'children' => json_encode([['title' => 'a'], ['title' => 'b']])]);
    $a = WrtScopedChild::where('title', 'a')->first();

    WrtSoftParent::find($parent->id)->updateWithSync(new Request, ['name' => 'P', 'children' => json_encode([['id' => $a->id, 'title' => 'a2']])]);

    expect(WrtScopedChild::query()->pluck('title')->all())->toBe(['a2']);
});

it('does not write a child that leaves the limited relation between the check and the write', function () {
    WrtParent::$childrenScope = fn ($relation) => $relation->orderBy('rank')->limit(2);
    $parent = wrtRefParent();
    $c1 = wrtRefInsertChild(['title' => 'c1', 'rank' => 1, 'wrt_parent_id' => $parent->id]);
    $c2 = wrtRefInsertChild(['title' => 'c2', 'rank' => 2, 'wrt_parent_id' => $parent->id]);
    wrtRefInsertChild(['title' => 'c3', 'rank' => 3, 'wrt_parent_id' => $parent->id]);
    // once c1 is written, c2 leaves the window: a new child takes its place
    WrtChild::saved(function (WrtChild $child) use ($c1, $parent) {
        if ((string) $child->getKey() === (string) $c1) {
            wrtRefInsertChild(['title' => 'c0', 'rank' => 0, 'wrt_parent_id' => $parent->id]);
        }
    });

    expect(fn () => $parent->updateWithSync(new Request, ['name' => 'P', 'single' => '[]', 'children' => json_encode([
        ['id' => (string) $c1, 'title' => 'c1 v2', 'rank' => 1],
        ['id' => (string) $c2, 'title' => 'c2 v2', 'rank' => 2],
    ])]))->toThrow(ReferencedConflictException::class, "A referenced document of relationship 'children' changed owner while it was being written.");

    expect(wrtRefTitles())->toBe(['c0', 'c1 v2', 'c2', 'c3']);
});

it('rejects a target scope that cannot filter a write before anything is written', function () {
    WrtTarget::$scope = fn ($query) => $query->groupBy('name');
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->drop();
    DB::connection('mongodb')->getCollection('wrt_sources')->drop();
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T', 'sources' => []]);

    expect(fn () => (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode([['ref_id' => (string) $target, 'name' => 'T']])]))
        ->toThrow(InvalidConfigurationException::class, "The query of 'wrt_targets' cannot filter a write");

    expect(WrtSource::query()->count())->toBe(0);
    WrtTarget::$scope = null;
});

it('keeps the legacy public write methods working', function () {
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->drop();
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T', 'sources' => []]);

    // storeEditAllItems() fills and saves the items
    $source = new WrtSource;
    $source->initDataForSync(new Request(['name' => 'S']), [], [], []);
    $source->storeEditAllItems(new Request(['name' => 'S']), 'add', []);
    expect(WrtSource::find($source->id)->name)->toBe('S');

    // processOneEmbeddedRelationship() writes the copy on the target of the document it processes
    $source->setMiniModels();
    $source->processOneEmbeddedRelationship(new Request, (object) ['ref_id' => (string) $target, 'name' => 'T'], 'EmbedsMany', WrtMiniTarget::class, 'targets', WrtTarget::class, 'sources', WrtMiniSource::class, 'update', true, false, true, false, true, 0, true, []);
    expect(WrtTarget::find((string) $target)->sources)->toHaveCount(1);

    // a target without key, a parent not stored: nothing to write
    (new WrtTarget)->updateRelationWithSync(new WrtMiniSource, 'sources', false, true);
    (new WrtParent)->deleteReferencedObj('children', (new WrtParent)->getMongoRelation()['children']);
    expect(WrtTarget::query()->count())->toBe(1);
});
