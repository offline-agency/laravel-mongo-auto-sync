<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Tests\Models\NstShelf;
use Tests\Models\WrtChild;
use Tests\Models\WrtTarget;

/*
 * "Writes" – fifth review of the integrated diff: a cancelled transactional sync rolls back the writes made before
 * the top-level save (P1); target writes and filter-option deletes on an unacknowledged write concern (w=0) do not
 * read the counts of their results (P2).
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
 * A shelf payload: its box is an embedded mini model with a relationship of its own, which is saved as a document
 * of nst_mini_boxes while the shelf is built (before the shelf itself is saved).
 *
 * @return array<string, string>
 */
function wrtRev5ShelfPayload(string $name): array
{
    return ['name' => $name, 'boxes' => json_encode([['ref_id' => 'box-1', 'label' => 'Box']]), 'boxes-tags-0' => json_encode([['ref_id' => 'tag-1', 'text' => 'Red']])];
}

function wrtRev5Count(string $collection): int
{
    return DB::connection('mongodb')->getCollection($collection)->countDocuments();
}

beforeEach(function () {
    foreach (['nst_shelves', 'nst_mini_boxes', 'wrt_targets', 'wrt_children'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
        // a transaction cannot create a collection on every server version
        DB::connection('mongodb')->getMongoDB()->createCollection($collection);
    }
});

// P1 ------------------------------------------------------------------------------------------------------------

it('rolls back the writes made before the save when a transactional store is cancelled', function (string $event) {
    wrtSkipTransactionOnStandalone(true);
    $calls = 0;
    NstShelf::{$event}(function () use (&$calls) {
        $calls++;

        return false;
    });

    $shelf = (new NstShelf)->storeWithSync(new Request, wrtRev5ShelfPayload('S'), ['transaction' => true]);

    expect($shelf->exists)->toBeFalse()
        ->and($calls)->toBe(1)
        ->and(wrtRev5Count('nst_shelves'))->toBe(0)
        ->and(wrtRev5Count('nst_mini_boxes'))->toBe(0);
})->with(['saving', 'creating']);

it('rolls back the writes made before the save when a transactional update is cancelled', function (string $event) {
    wrtSkipTransactionOnStandalone(true);
    $shelf = (new NstShelf)->storeWithSync(new Request, wrtRev5ShelfPayload('S'));
    $boxes = DB::connection('mongodb')->getCollection('nst_mini_boxes')->find()->toArray();
    $cancel = true;
    NstShelf::{$event}(function () use (&$cancel) {
        return $cancel ? false : null;
    });

    $shelf->updateWithSync(new Request, wrtRev5ShelfPayload('S2'), ['transaction' => true]);

    expect(DB::connection('mongodb')->getCollection('nst_mini_boxes')->find()->toArray())->toEqual($boxes)
        ->and(NstShelf::find($shelf->id)->name)->toBe('S')
        ->and($shelf->name)->toBe('S')
        ->and($shelf->isDirty())->toBeFalse();

    // a retry on the same instance writes everything
    $cancel = false;
    $shelf->updateWithSync(new Request, wrtRev5ShelfPayload('S2'), ['transaction' => true]);
    expect(NstShelf::find($shelf->id)->name)->toBe('S2');
})->with(['saving', 'updating']);

it('keeps the writes made before the save when a store without transaction is cancelled', function () {
    NstShelf::saving(fn () => false);

    $shelf = (new NstShelf)->storeWithSync(new Request, wrtRev5ShelfPayload('S'));

    // the documented limit: without a transaction, the nested mini model document stays written
    expect($shelf->exists)->toBeFalse()
        ->and(wrtRev5Count('nst_shelves'))->toBe(0)
        ->and(wrtRev5Count('nst_mini_boxes'))->toBe(1);
});

it('leaves the caller transaction to the caller when a joined sync is cancelled', function () {
    wrtSkipTransactionOnStandalone(true);
    NstShelf::saving(fn () => false);

    DB::connection('mongodb')->transaction(function () {
        $shelf = (new NstShelf)->storeWithSync(new Request, wrtRev5ShelfPayload('S'), ['transaction' => true]);
        expect($shelf->exists)->toBeFalse();
    });

    // the caller's transaction is not aborted by a cancelled save inside it: the caller decides
    expect(wrtRev5Count('nst_shelves'))->toBe(0)
        ->and(wrtRev5Count('nst_mini_boxes'))->toBe(1);
});

// P2 ------------------------------------------------------------------------------------------------------------

/**
 * A copy of the test connection with an unacknowledged write concern.
 */
function wrtRev5UnacknowledgedConnection(): string
{
    $config = config('database.connections.mongodb');
    $config['options'] = ['w' => 0] + ($config['options'] ?? []);
    config()->set('database.connections.mongodb_w0', $config);
    DB::purge('mongodb_w0');

    return 'mongodb_w0';
}

/**
 * Wait for an unacknowledged write to be applied.
 */
function wrtRev5Eventually(callable $condition): bool
{
    foreach (range(1, 50) as $attempt) {
        if ($condition()) {
            return true;
        }
        usleep(20000);
    }

    return false;
}

it('writes and removes target copies on an unacknowledged write concern', function () {
    $connection = wrtRev5UnacknowledgedConnection();
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => [], 'main_source' => null]);
    $model = (new WrtTarget)->setConnection($connection);
    $targets = TargetWriter::find($model, [(string) $id]);
    $mini = ['ref_id' => 'source-1', 'name' => 'S'];
    $copies = fn () => DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    TargetWriter::upsert($model, $targets, 'sources', $mini, true);
    TargetWriter::upsert($model, $targets, 'main_source', $mini, false);
    expect(wrtRev5Eventually(fn () => count($copies()['sources']) === 1 && $copies()['main_source'] !== null))->toBeTrue();

    TargetWriter::remove($model, $targets, 'sources', 'source-1', false, true);
    expect(wrtRev5Eventually(fn () => $copies()['sources'] === []))->toBeTrue();

    // a target outside the scope cannot be reported without an acknowledgement: nothing is thrown
    WrtTarget::$scope = fn ($query) => $query->where('name', 'other');
    TargetWriter::upsert($model, $targets, 'sources', $mini, true);
    WrtTarget::$scope = null;
    expect($copies()['sources'])->toBe([]);
})->after(fn () => WrtTarget::$scope = null);

it('deletes with filter options on an unacknowledged write concern', function () {
    $connection = wrtRev5UnacknowledgedConnection();
    DB::connection('mongodb')->getCollection('wrt_children')->insertMany([['title' => 'a'], ['title' => 'b']]);

    // let, not collation: the driver refuses a collation on an unacknowledged write
    $deleted = (new WrtChild)->setConnection($connection)->newQuery()->whereRaw(['$expr' => ['$eq' => ['$title', '$$t']]])
        ->withFilterOptions(['let' => ['t' => 'a']])->delete();

    // as laravel-mongodb's delete: an unacknowledged write reports 0
    expect($deleted)->toBe(0)
        ->and(wrtRev5Eventually(fn () => wrtRev5Count('wrt_children') === 1))->toBeTrue();
});
