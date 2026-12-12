<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – item 2: the target lookup honours the target model's global scopes (tenant, collation, $expr + let);
 * the atomic write that follows carries the same constraints and filter options, so it cannot reach a document
 * outside the scope, and a target that left the scope between the read and the write is reported.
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
 * @return array<string, mixed>
 */
function wrtScopeTarget(string $id): array
{
    return (array) DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

function wrtScopeInsertTarget(array $values): string
{
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'sources' => []] + $values);

    return (string) $id;
}

function wrtScopeStore(string $targetId, bool $transaction = false): WrtSource
{
    return (new WrtSource)->storeWithSync(new Request, [
        'name' => 'S',
        'targets' => json_encode([['ref_id' => $targetId, 'name' => 'T']]),
        'main' => json_encode([['ref_id' => $targetId, 'name' => 'T']]),
    ], ['transaction' => $transaction]);
}

/**
 * Move the target to another tenant right after it is read (between the lookup and the write).
 */
function wrtScopeMoveAfterRead(string $targetId, string $tenant): void
{
    WrtTarget::retrieved(function (WrtTarget $target) use ($targetId, $tenant) {
        if ((string) $target->getKey() === $targetId) {
            DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => new ObjectId($targetId)], ['$set' => ['tenant' => $tenant]]);
        }
    });
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

afterEach(function () {
    WrtTarget::$scope = null;
});

dataset('wrt tenant scopes', [
    'where' => [fn ($query) => $query->where('tenant', 't1')],
    '$expr with let' => [function ($query) {
        $query->whereRaw(['$expr' => ['$eq' => ['$tenant', '$$tenant']]]);
        $query->getQuery()->options(['let' => ['tenant' => 't1']]);
    }],
]);

it('writes the copy on a target found through a collation scope', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = function ($query) {
        $query->where('tenant', 't1');
        $query->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
    };
    $id = wrtScopeInsertTarget(['name' => 'T', 'tenant' => 'T1']);

    $source = wrtScopeStore($id);

    expect(wrtScopeTarget($id)['sources'])->toHaveCount(1)
        ->and(wrtScopeTarget($id)['sources'][0]['ref_id'])->toBe($source->id)
        ->and(wrtScopeTarget($id)['main_source']['ref_id'])->toBe($source->id);
})->with(['synchronous' => [false], 'background' => [true]]);

it('writes the copy on a target found through a tenant scope', function (Closure $scope, bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = $scope;
    $id = wrtScopeInsertTarget(['name' => 'T', 'tenant' => 't1']);

    $source = wrtScopeStore($id);

    expect(wrtScopeTarget($id)['sources'])->toHaveCount(1)
        ->and(wrtScopeTarget($id)['sources'][0]['ref_id'])->toBe($source->id);
})->with('wrt tenant scopes')->with(['synchronous' => [false], 'background' => [true]]);

it('does not write a target that leaves the scope between the read and the write', function (Closure $scope, bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = $scope;
    $id = wrtScopeInsertTarget(['name' => 'T', 'tenant' => 't1']);
    wrtScopeMoveAfterRead($id, 't2');

    expect(fn () => wrtScopeStore($id))->toThrow(ConstrainedWriteMissedException::class, "A target of 'sources' (Tests\\Models\\WrtTarget) no longer matches its global scopes: its copy was not written.");

    expect(wrtScopeTarget($id)['sources'])->toBe([])
        ->and(wrtScopeTarget($id))->not->toHaveKey('main_source')
        ->and(wrtScopeTarget($id)['tenant'])->toBe('t2');
})->with('wrt tenant scopes')->with(['synchronous' => [false], 'background' => [true]]);

it('does not remove the copy from a target that left the scope', function (bool $background) {
    WrtTarget::$scope = fn ($query) => $query->where('tenant', 't1');
    $id = wrtScopeInsertTarget(['name' => 'T', 'tenant' => 't1']);
    $source = wrtScopeStore($id);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => new ObjectId($id)], ['$set' => ['tenant' => 't2']]);

    WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'S', 'targets' => '[]', 'main' => '[]']);

    expect(wrtScopeTarget($id)['sources'])->toHaveCount(1)
        ->and(wrtScopeTarget($id)['main_source']['ref_id'])->toBe($source->id);
})->with(['synchronous' => [false], 'background' => [true]]);

it('does not write a target that leaves the scope during a transaction', function () {
    wrtSkipTransactionOnStandalone(true);
    WrtTarget::$scope = fn ($query) => $query->where('tenant', 't1');
    $id = wrtScopeInsertTarget(['name' => 'T', 'tenant' => 't1']);
    wrtScopeMoveAfterRead($id, 't2');

    // the write conflicts with the change: the transaction is retried and no longer finds the target
    $source = wrtScopeStore($id, transaction: true);

    expect(WrtSource::query()->count())->toBe(1)
        ->and(WrtSource::find($source->id)->targets)->toHaveCount(1)
        ->and(wrtScopeTarget($id)['sources'])->toBe([])
        ->and(wrtScopeTarget($id)['tenant'])->toBe('t2');
});

it('skips a target deleted between the read and the write', function () {
    WrtTarget::$scope = fn ($query) => $query->where('tenant', 't1');
    $id = wrtScopeInsertTarget(['name' => 'T', 'tenant' => 't1']);
    WrtTarget::retrieved(fn () => DB::connection('mongodb')->getCollection('wrt_targets')->deleteOne(['_id' => new ObjectId($id)]));

    $source = wrtScopeStore($id);

    expect(WrtSource::find($source->id)->targets)->toHaveCount(1)
        ->and(DB::connection('mongodb')->getCollection('wrt_targets')->countDocuments())->toBe(0);
});
