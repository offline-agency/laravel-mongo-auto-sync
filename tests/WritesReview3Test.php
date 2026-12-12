<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use Tests\Models\WrtChild;
use Tests\Models\WrtSoftParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – third review of the integrated diff: a builder delete with filter options keeps Eloquent's delete
 * semantics (soft deletes, limit 1) (P1); targets are looked up after the source is saved, so a scope that reads
 * the persisted source sees the new state (P2).
 */

const WRT_REV3_COLLATION = ['locale' => 'en', 'strength' => 2];

/**
 * @return list<array<string, mixed>>
 */
function wrtRev3Documents(string $collection): array
{
    return array_map(fn ($document) => (array) $document, DB::connection('mongodb')->getCollection($collection)
        ->find([], ['sort' => ['_id' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray());
}

beforeEach(function () {
    foreach (['wrt_soft_parents', 'wrt_children', 'wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtChild::$scope = null;
    WrtTarget::$scope = null;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

afterEach(function () {
    WrtChild::$scope = null;
    WrtTarget::$scope = null;
});

// P1 ------------------------------------------------------------------------------------------------------------

it('soft deletes through a builder delete with filter options', function () {
    DB::connection('mongodb')->getCollection('wrt_soft_parents')->insertMany([['name' => 'P'], ['name' => 'Q']]);

    $deleted = WrtSoftParent::query()->where('name', 'p')->withFilterOptions(['collation' => WRT_REV3_COLLATION])->delete();

    $documents = wrtRev3Documents('wrt_soft_parents');
    expect($deleted)->toBe(1)
        ->and($documents)->toHaveCount(2)
        ->and($documents[0]['deleted_at'] ?? null)->not->toBeNull()
        ->and($documents[1])->not->toHaveKey('deleted_at')
        ->and(WrtSoftParent::query()->pluck('name')->all())->toBe(['Q']);
});

it('force deletes through a builder delete with filter options', function () {
    DB::connection('mongodb')->getCollection('wrt_soft_parents')->insertMany([['name' => 'P'], ['name' => 'Q']]);

    WrtSoftParent::query()->where('name', 'p')->withFilterOptions(['collation' => WRT_REV3_COLLATION])->forceDelete();

    expect(array_column(wrtRev3Documents('wrt_soft_parents'), 'name'))->toBe(['Q']);
});

it('deletes one document through a builder delete with filter options and limit 1', function () {
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([['title' => 'A'], ['title' => 'a'], ['title' => 'b']]);

    $deleted = WrtChild::query()->where('title', 'a')->limit(1)->withFilterOptions(['collation' => WRT_REV3_COLLATION])->delete();

    expect($deleted)->toBe(1)
        ->and(array_column(wrtRev3Documents('wrt_children'), 'title'))->toHaveCount(2);
});

it('updates with filter options as laravel-mongodb updates without them', function (?int $limit) {
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([['title' => 'A'], ['title' => 'a'], ['title' => 'b']]);
    $query = fn () => WrtChild::query()->where('title', 'a')->when($limit !== null, fn (EloquentBuilder $query) => $query->limit($limit));

    // the reference: laravel-mongodb's own update (updateMany, the limit is not applied by MongoDB updates)
    $plain = $query()->where('title', 'a')->update(['rank' => 1]);
    $collated = $query()->withFilterOptions(['collation' => WRT_REV3_COLLATION])->update(['rank' => 2]);

    expect($plain)->toBe(1)
        ->and($collated)->toBe(2)
        ->and(array_column(wrtRev3Documents('wrt_children'), 'rank', 'title'))->toBe(['A' => 2, 'a' => 2]);
})->with(['no limit' => [null], 'limit 1' => [1]]);

// P2 ------------------------------------------------------------------------------------------------------------

/**
 * A target scope whose eligibility depends on the persisted sources: a target is visible only while a source named
 * "active" is stored.
 */
function wrtRev3ScopeOnPersistedSource(): void
{
    WrtTarget::$scope = function (EloquentBuilder $query) {
        // through the query builder: inside a transaction it reads with the transaction's session
        if (! WrtSource::query()->where('name', 'active')->exists()) {
            $query->whereRaw(['_id' => ['$exists' => false]]);
        }
    };
}

function wrtRev3Payload(string $name, string $target): array
{
    return ['name' => $name, 'main' => '[]', 'targets' => json_encode([['ref_id' => $target, 'name' => 'T']])];
}

it('looks the targets up after the source is saved', function (bool $transaction) {
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if ($transaction && ! isset($hello['setName'])) {
        test()->markTestSkipped('Transactions need a replica set.');
    }
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T', 'sources' => []]);
    wrtRev3ScopeOnPersistedSource();
    $source = (new WrtSource)->storeWithSync(new Request, wrtRev3Payload('draft', (string) $target), ['transaction' => $transaction]);
    expect(wrtRev3Documents('wrt_targets')[0]['sources'])->toBe([]);

    $source->updateWithSync(new Request, wrtRev3Payload('active', (string) $target), ['transaction' => $transaction]);

    expect(array_column(wrtRev3Documents('wrt_targets')[0]['sources'], 'ref_id'))->toBe([$source->id]);
})->with(['no transaction' => [false], 'transaction' => [true]]);

it('looks the targets up after the source is saved on the background path', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T', 'sources' => []]);
    wrtRev3ScopeOnPersistedSource();
    $source = (new WrtSource)->storeWithSync(new Request, wrtRev3Payload('draft', (string) $target));

    $source->updateWithSync(new Request, wrtRev3Payload('active', (string) $target));

    expect(array_column(wrtRev3Documents('wrt_targets')[0]['sources'], 'ref_id'))->toBe([$source->id]);
});

it('looks no target up when the save is cancelled', function () {
    $target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T', 'sources' => []]);
    $reads = 0;
    WrtTarget::retrieved(function () use (&$reads) {
        $reads++;
    });
    WrtSource::saving(fn () => false);

    $source = (new WrtSource)->storeWithSync(new Request, wrtRev3Payload('S', (string) $target));

    expect($source->exists)->toBeFalse()
        ->and($reads)->toBe(0)
        ->and(wrtRev3Documents('wrt_targets')[0]['sources'])->toBe([]);
});

it('still rejects a target reference without ref_id before the first write', function () {
    expect(fn () => (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode([['name' => 'T']])]))
        ->toThrow(InvalidConfigurationException::class, 'ref_id attribute not found');

    expect(wrtRev3Documents('wrt_sources'))->toBe([]);
});

it('still rejects a target scope that cannot filter a write before the first write', function () {
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->groupBy('name');

    expect(fn () => (new WrtSource)->storeWithSync(new Request, wrtRev3Payload('S', (string) new ObjectId)))
        ->toThrow(InvalidConfigurationException::class);

    expect(wrtRev3Documents('wrt_sources'))->toBe([]);
});
