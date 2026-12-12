<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Console\Analyse\TargetReader;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Relationships\ReferencedWritePlanner;
use Tests\Models\WrtCodedChild;
use Tests\Models\WrtCodedParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – last review round: before-query hooks and the batched target reads (P2-1), referenced children with a
 * custom string primary key (P2-2).
 */

/**
 * @return list<string>
 */
function wrtRev11Titles(): array
{
    $titles = [];
    foreach (DB::connection('mongodb')->getCollection('wrt_coded_children')->find([], ['sort' => ['code' => 1]]) as $child) {
        $titles[$child['code']] = $child['title'];
    }

    return $titles;
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'wrt_coded_parents', 'wrt_coded_children', 'wrt_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    IdBatch::flushCollations();
});

afterEach(function () {
    WrtTarget::$scope = null;
});

// P2-1 ----------------------------------------------------------------------------------------------------------

it('decides the batch on the query its before-query hooks shaped', function (Closure $hook, ?string $reason) {
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->getQuery()->beforeQuery($hook);

    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBe($reason);
})->with([
    'limit' => [fn ($query) => $query->limit(1), 'its query uses limit'],
    'skip' => [fn ($query) => $query->skip(1), 'its query uses skip'],
    'sort' => [fn ($query) => $query->orderBy('name'), 'its query uses sort'],
    'collation option' => [fn ($query) => $query->options(['collation' => ['locale' => 'en', 'strength' => 2]]), 'its query uses collation'],
    '$where filter' => [fn ($query) => $query->whereRaw(['$where' => 'true']), 'its filter uses $where'],
    // laravel-mongodb never runs the after-query callbacks of its query builder (get() does not apply them): such
    // a callback, added here or by a hook, changes no read
    'query builder after-query callback' => [fn ($query) => $query->afterQuery(fn ($result) => array_slice($result, 0, 1)), null],
]);

it('syncs every target when a before-query hook adds a query builder after-query callback', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->getQuery()->beforeQuery(fn ($base) => $base->afterQuery(fn ($result) => array_slice($result, 0, 1)));
    $ids = [new ObjectId, new ObjectId, new ObjectId];
    DB::connection('mongodb')->getCollection('wrt_targets')->insertMany(array_map(fn ($id) => ['_id' => $id, 'name' => 'T', 'sources' => []], $ids));

    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode(array_map(fn ($id) => ['ref_id' => (string) $id, 'name' => 'T'], $ids))]);

    foreach ($ids as $id) {
        $copies = DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $id])['sources'];
        expect(count($copies))->toBe(1)
            ->and($copies[0]['ref_id'])->toBe($source->id);
    }
})->with(['sync' => false, 'background' => true])->after(fn () => config()->set('laravel-mongo-auto-sync.use_background_sync', false));

it('answers every reference of the analyser batch when a before-query hook adds a query builder after-query callback', function () {
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->getQuery()->beforeQuery(fn ($base) => $base->afterQuery(fn ($result) => array_slice($result, 0, 1)));
    $ids = [new ObjectId, new ObjectId, new ObjectId];
    DB::connection('mongodb')->getCollection('wrt_targets')->insertMany(array_map(fn ($id) => ['_id' => $id, 'name' => 'T', 'sources' => [['ref_id' => 'source-1']]], $ids));
    $reader = new TargetReader(WrtTarget::class, 'sources');

    expect($reader->fallbackReason)->toBeNull();
    $reader->prefetch(array_map('strval', $ids), ['source-1']);
    foreach ($ids as $id) {
        // as the per-reference read answers it
        expect($reader->lookup((string) $id, 'source-1'))->toBe([true, 'source-1', 'oid:'.$id])
            ->and(WrtTarget::query()->whereKey((string) $id)->first())->not->toBeNull();
    }
});

// flushCollations() ------------------------------------------------------------------------------------------------

it('looks the default collation up again after flushCollations()', function () {
    $database = DB::connection('mongodb')->getMongoDB();
    $database->createCollection('wrt_targets', ['collation' => ['locale' => 'en', 'strength' => 2]]);
    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBe('its collection has a default collation');

    // recreated without a default collation: the cached answer stands until the cache is flushed
    $database->dropCollection('wrt_targets');
    $database->createCollection('wrt_targets');
    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBe('its collection has a default collation');

    IdBatch::flushCollations();
    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBeNull();
});

// P2-2 ----------------------------------------------------------------------------------------------------------

it('rejects a referenced relationship whose child model has a custom primary key before writing anything', function (bool $transaction) {
    wrtSkipTransactionOnStandaloneRev11($transaction);
    $message = "Relationship 'children' needs a child model keyed by _id: ".WrtCodedChild::class." uses the primary key 'code'.";
    $parentId = (string) new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_coded_parents')->insertOne(['_id' => new ObjectId($parentId), 'name' => 'P']);
    DB::connection('mongodb')->getCollection('wrt_coded_children')->insertMany([
        ['code' => 'a', 'title' => 'a', 'wrt_coded_parent_id' => $parentId],
        ['code' => 'b', 'title' => 'b', 'wrt_coded_parent_id' => $parentId],
        ['code' => 'c', 'title' => 'c', 'wrt_coded_parent_id' => 'other'],
    ]);
    DB::connection('mongodb')->getCollection('wrt_children')->insertOne(['title' => 'other child', 'rank' => 1, 'wrt_coded_parent_id' => $parentId]);
    $untouched = ['a' => 'a', 'b' => 'b', 'c' => 'c'];

    // a new parent: nothing is stored
    expect(fn () => (new WrtCodedParent)->storeWithSync(new Request, ['name' => 'N', 'others' => '[]', 'children' => json_encode([['title' => 'new']])], ['transaction' => $transaction]))
        ->toThrow(InvalidConfigurationException::class, $message)
        ->and(DB::connection('mongodb')->getCollection('wrt_coded_parents')->countDocuments())->toBe(1);

    // an update of a child named by its key, and of the parent
    expect(fn () => WrtCodedParent::find($parentId)->updateWithSync(new Request, ['name' => 'P v2', 'others' => '[]', 'children' => json_encode([['id' => 'a', 'title' => 'a v2']])], ['transaction' => $transaction]))
        ->toThrow(InvalidConfigurationException::class, $message)
        ->and(WrtCodedParent::find($parentId)->name)->toBe('P')
        ->and(wrtRev11Titles())->toBe($untouched);

    // a delete that would delete the children (onParentDelete = delete)
    expect(fn () => WrtCodedParent::find($parentId)->destroyWithSync(true, ['transaction' => $transaction]))
        ->toThrow(InvalidConfigurationException::class, $message)
        ->and(WrtCodedParent::find($parentId))->not->toBeNull()
        ->and(wrtRev11Titles())->toBe($untouched)
        ->and(DB::connection('mongodb')->getCollection('wrt_children')->countDocuments(['wrt_coded_parent_id' => $parentId]))->toBe(1);
})->with(['no transaction' => [false], 'transaction' => [true]]);

it('accepts the child models keyed by _id or by its id alias', function (string $key) {
    $child = new class extends WrtCodedChild {};
    $child->setKeyName($key);

    ReferencedWritePlanner::assertKeyedById('children', $child);

    expect($child->getKeyName())->toBe($key);
})->with(['_id', 'id']);

function wrtSkipTransactionOnStandaloneRev11(bool $transaction): void
{
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if ($transaction && ! isset($hello['setName'])) {
        test()->markTestSkipped('Transactions need a replica set.');
    }
}
