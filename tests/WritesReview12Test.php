<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Console\Analyse\TargetReader;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use Tests\Fixtures\FirstOnlyBuilder;
use Tests\Fixtures\FirstOnlyQueryBuilder;
use Tests\Models\WrtChild;
use Tests\Models\WrtCodedParent;
use Tests\Models\WrtCollTarget;
use Tests\Models\WrtParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – review round 12: destroyWithSync(false) and child keys, read paths that reshape the results of get()
 * (Eloquent builder, query builder, collection of the model).
 */

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'wrt_parents', 'wrt_children', 'wrt_coded_parents', 'wrt_coded_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

// 1 -------------------------------------------------------------------------------------------------------------

it('deletes only the parent without the cascade, whatever the key of its referenced children', function () {
    $parentId = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_coded_parents')->insertOne(['_id' => $parentId, 'name' => 'P']);
    DB::connection('mongodb')->getCollection('wrt_coded_children')->insertOne(['code' => 'a', 'title' => 'a', 'wrt_coded_parent_id' => (string) $parentId]);
    DB::connection('mongodb')->getCollection('wrt_children')->insertOne(['title' => 'o', 'rank' => 1, 'wrt_coded_parent_id' => (string) $parentId]);

    WrtCodedParent::find((string) $parentId)->destroyWithSync(false);

    expect(DB::connection('mongodb')->getCollection('wrt_coded_parents')->countDocuments())->toBe(0)
        ->and(DB::connection('mongodb')->getCollection('wrt_coded_children')->countDocuments())->toBe(1)
        ->and(DB::connection('mongodb')->getCollection('wrt_children')->countDocuments())->toBe(1);
});

// 2 -------------------------------------------------------------------------------------------------------------

it('reads id by id a target model whose read path reshapes the results of get()', function (string $reshape, string $reason) {
    WrtTarget::$reshape = $reshape;

    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBe($reason);
})->with([
    'Eloquent builder' => ['builder', 'its Eloquent builder '.FirstOnlyBuilder::class.' is not one the package reads in batches'],
    'query builder' => ['query', 'its query builder '.FirstOnlyQueryBuilder::class.' is not one the package reads in batches'],
]);

it('reads id by id a target model that overrides newCollection()', function () {
    expect(IdBatch::fallbackReason(WrtCollTarget::query()))->toBe('its model overrides newCollection()');
});

it('batches the package\'s own read path', function () {
    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBeNull()
        ->and(IdBatch::fallbackReason(WrtSource::query()))->toBeNull();
});

it('syncs every target of a model whose read path keeps only the first result', function (string $reshape) {
    WrtTarget::$reshape = $reshape;
    $ids = [new ObjectId, new ObjectId, new ObjectId];
    DB::connection('mongodb')->getCollection('wrt_targets')->insertMany(array_map(fn ($id) => ['_id' => $id, 'name' => 'T', 'sources' => []], $ids));

    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode(array_map(fn ($id) => ['ref_id' => (string) $id, 'name' => 'T'], $ids))]);

    foreach ($ids as $id) {
        $copies = DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $id])['sources'];
        expect(count($copies))->toBe(1)
            ->and($copies[0]['ref_id'])->toBe($source->id);
    }
})->with(['builder', 'query']);

it('finds every target in analyse when the target model keeps only the first result of a read', function (string $reshape) {
    $model = $reshape === 'collection' ? WrtCollTarget::class : WrtTarget::class;
    WrtTarget::$reshape = $reshape === 'collection' ? null : $reshape;
    $ids = [new ObjectId, new ObjectId, new ObjectId];
    DB::connection('mongodb')->getCollection('wrt_targets')->insertMany(array_map(fn ($id) => ['_id' => $id, 'name' => 'T', 'sources' => [['ref_id' => 'source-1']]], $ids));
    $reader = new TargetReader($model, 'sources');

    $reader->prefetch(array_map('strval', $ids), ['source-1']);
    foreach ($ids as $id) {
        expect($reader->lookup((string) $id, 'source-1'))->toBe([true, 'source-1', 'oid:'.$id]);
    }
})->with(['builder', 'query', 'collection']);

// 3 -------------------------------------------------------------------------------------------------------------

it('rejects before any write a child that a reshaping child read does not hold', function (string $reshape, bool $transaction) {
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if ($transaction && ! isset($hello['setName'])) {
        test()->markTestSkipped('Transactions need a replica set.');
    }
    $parentId = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_parents')->insertOne(['_id' => $parentId, 'name' => 'P']);
    $children = [new ObjectId, new ObjectId];
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([
        ['_id' => $children[0], 'title' => 'c1', 'rank' => 1, 'wrt_parent_id' => (string) $parentId],
        ['_id' => $children[1], 'title' => 'c2', 'rank' => 2, 'wrt_parent_id' => (string) $parentId],
    ]);
    WrtChild::$reshape = $reshape;
    $parent = WrtParent::find((string) $parentId);
    $commands = [];
    DB::connection('mongodb')->listen(function ($query) use (&$commands) {
        $commands[] = $query->sql;
    });

    // the relation, as its read path answers it, holds c1 only
    expect(fn () => $parent->updateWithSync(new Request, ['name' => 'P v2', 'single' => '[]', 'children' => json_encode([['id' => (string) $children[1], 'title' => 'c2 v2', 'rank' => 2]])], ['transaction' => $transaction]))
        ->toThrow(InvalidRequestException::class, "Referenced document not found in relationship 'children'.");

    $writes = array_filter($commands, fn ($command) => is_string($command) && preg_match('/"(update|delete|insert)"/', $command) === 1);
    expect(DB::connection('mongodb')->getCollection('wrt_parents')->findOne(['_id' => $parentId])['name'])->toBe('P')
        ->and(DB::connection('mongodb')->getCollection('wrt_children')->countDocuments())->toBe(2)
        ->and($writes)->toBe([]);
})->with(['builder', 'query'])->with(['no transaction' => [false], 'transaction' => [true]]);
