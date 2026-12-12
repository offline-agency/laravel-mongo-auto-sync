<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\WrtChild;
use Tests\Models\WrtParent;
use Tests\Models\WrtSource;

/*
 * "Writes" – item 3: a saving / updating / deleting listener that returns false cancels the whole operation: no
 * temporary list is persisted, no target copy is written or removed, no referenced child is touched. A retry on
 * the same instance computes the cleanup from the stored state.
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
 * @return list<string>
 */
function wrtCancelCopies(string $targetId): array
{
    $raw = (array) DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => new ObjectId($targetId)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return array_map(fn (array $mini) => (string) $mini['ref_id'], $raw['sources'] ?? []);
}

function wrtCancelMain(string $targetId): ?string
{
    $raw = (array) DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => new ObjectId($targetId)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return isset($raw['main_source']['ref_id']) ? (string) $raw['main_source']['ref_id'] : null;
}

/**
 * @return array<string, mixed>
 */
function wrtCancelRawSource(string $id): array
{
    return (array) DB::connection('mongodb')->getCollection('wrt_sources')
        ->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

function wrtCancelTarget(string $name): string
{
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => $name, 'sources' => []]);

    return (string) $id;
}

/**
 * @return array<string, string>
 */
function wrtCancelPayload(string $targetId, string $name): array
{
    return [
        'name' => $name,
        'targets' => json_encode([['ref_id' => $targetId, 'name' => 'T']]),
        'main' => json_encode([['ref_id' => $targetId, 'name' => 'T']]),
    ];
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'wrt_parents', 'wrt_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    $this->cancel = null;
    $cancel = &$this->cancel;
    foreach (['saving', 'updating', 'deleting'] as $event) {
        $listener = function () use (&$cancel, $event) {
            return $cancel === $event ? false : null;
        };
        WrtSource::{$event}($listener);
        WrtParent::{$event}($listener);
    }
});

dataset('wrt cancelling events', ['saving', 'updating']);
dataset('wrt sync modes', [
    'synchronous' => [false, false],
    'synchronous, transaction' => [false, true],
    'background' => [true, false],
    'background, transaction' => [true, true],
]);

it('writes no target when the update is cancelled, and a retry on the same instance cleans the old target', function (string $event, bool $background, bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $t1 = wrtCancelTarget('T1');
    $t2 = wrtCancelTarget('T2');
    $source = (new WrtSource)->storeWithSync(new Request, wrtCancelPayload($t1, 'S'));
    $source = WrtSource::find($source->id);
    $before = wrtCancelRawSource($source->id);

    $this->cancel = $event;
    $source->updateWithSync(new Request, wrtCancelPayload($t2, 'S2'), ['transaction' => $transaction]);

    // nothing written, and no half-built value left in memory for a later save()
    expect(wrtCancelRawSource($source->id))->toEqual($before)
        ->and($source->isDirty())->toBeFalse()
        ->and($source->name)->toBe('S')
        ->and(wrtCancelCopies($t1))->toBe([$source->id])
        ->and(wrtCancelMain($t1))->toBe($source->id)
        ->and(wrtCancelCopies($t2))->toBe([])
        ->and(wrtCancelMain($t2))->toBeNull();

    $this->cancel = null;
    $source->updateWithSync(new Request, wrtCancelPayload($t2, 'S2'), ['transaction' => $transaction]);

    // the synchronous path cleans EmbedsMany targets only (unchanged since 3.x): the old EmbedsOne copy stays
    expect(wrtCancelRawSource($source->id)['targets'][0]['ref_id'])->toBe($t2)
        ->and(wrtCancelCopies($t1))->toBe([])
        ->and(wrtCancelMain($t1))->toBe($background ? null : $source->id)
        ->and(wrtCancelCopies($t2))->toBe([$source->id])
        ->and(wrtCancelMain($t2))->toBe($source->id);
})->with('wrt cancelling events')->with('wrt sync modes');

it('touches no target and no referenced child when destroyWithSync is cancelled', function (bool $background, bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $t1 = wrtCancelTarget('T1');
    $source = (new WrtSource)->storeWithSync(new Request, wrtCancelPayload($t1, 'S'));
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'children' => json_encode([['title' => 'c1', 'rank' => 1]]), 'single' => json_encode([['title' => 'o', 'rank' => 1]])]);

    $this->cancel = 'deleting';
    WrtSource::find($source->id)->destroyWithSync(true, ['transaction' => $transaction]);
    WrtParent::find($parent->id)->destroyWithSync(true, ['transaction' => $transaction]);

    expect(WrtSource::find($source->id))->not->toBeNull()
        ->and(wrtCancelCopies($t1))->toBe([$source->id])
        ->and(wrtCancelMain($t1))->toBe($source->id)
        ->and(WrtParent::find($parent->id))->not->toBeNull()
        ->and(WrtChild::query()->count())->toBe(2);

    $this->cancel = null;
    WrtSource::find($source->id)->destroyWithSync(true, ['transaction' => $transaction]);
    WrtParent::find($parent->id)->destroyWithSync(true, ['transaction' => $transaction]);

    expect(wrtCancelCopies($t1))->toBe([])
        ->and(wrtCancelMain($t1))->toBe($background ? null : $source->id)
        ->and(WrtChild::query()->count())->toBe(0);
})->with('wrt sync modes');

it('modifies no referenced child when the parent update is cancelled', function (string $event, bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    $parent = (new WrtParent)->storeWithSync(new Request, ['name' => 'P', 'children' => json_encode([['title' => 'c1', 'rank' => 1], ['title' => 'c2', 'rank' => 2]]), 'single' => '[]']);
    $parent = WrtParent::find($parent->id);
    $c1 = WrtChild::where('title', 'c1')->first();

    $this->cancel = $event;
    $parent->updateWithSync(new Request, ['name' => 'P2', 'children' => json_encode([['id' => $c1->id, 'title' => 'c1 v2', 'rank' => 1], ['title' => 'c3', 'rank' => 3]]), 'single' => json_encode([['title' => 'o', 'rank' => 1]])], ['transaction' => $transaction]);

    expect(WrtChild::query()->orderBy('rank')->pluck('title')->all())->toBe(['c1', 'c2'])
        ->and(WrtParent::find($parent->id)->name)->toBe('P');
})->with('wrt cancelling events')->with(['no transaction' => [false], 'transaction' => [true]]);

it('creates nothing and writes no target when the creation is cancelled', function (string $event, bool $background, bool $transaction) {
    wrtSkipTransactionOnStandalone($transaction);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $t1 = wrtCancelTarget('T1');
    WrtSource::creating(function () use (&$event) {
        return $event === 'creating' ? false : null;
    });
    $this->cancel = $event;

    $source = (new WrtSource)->storeWithSync(new Request, wrtCancelPayload($t1, 'S'), ['transaction' => $transaction]);

    expect($source->exists)->toBeFalse()
        ->and(WrtSource::query()->count())->toBe(0)
        ->and(wrtCancelCopies($t1))->toBe([])
        ->and(wrtCancelMain($t1))->toBeNull();

    $this->cancel = null;
    $event = null;
    $source = $source->storeWithSync(new Request, wrtCancelPayload($t1, 'S'), ['transaction' => $transaction]);

    expect(WrtSource::query()->count())->toBe(1)
        ->and(wrtCancelCopies($t1))->toBe([$source->id]);
})->with(['saving', 'creating'])->with('wrt sync modes');
