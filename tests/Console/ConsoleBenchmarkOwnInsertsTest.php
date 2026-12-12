<?php

/*
 * mongo-sync:benchmark works only on the documents its own save() calls inserted: a document a model listener inserts
 * into the same collection during a save is not the run's and is never read, touched or deleted by it. Inside an
 * active MongoDB transaction its raw cleanup runs in the transaction's session, so the inserted documents are removed
 * before the transaction commits.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Models\ConListenerInsert;
use Tests\Models\ConSoftCancelled;
use Tests\Models\Soft;

use function Termwind\renderUsing;

const CON_OWN_COLLECTIONS = ['con_listener_inserts', 'con_listener_elsewhere', 'con_soft_cancelled', 'soft'];

beforeEach(function () {
    ConListenerInsert::$listen = false;
    foreach (CON_OWN_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getCollection($collection)->deleteMany([]);
    }
});

afterEach(function () {
    ConListenerInsert::$listen = false;
    foreach (CON_OWN_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getCollection($collection)->deleteMany([]);
    }
});

/**
 * @param  array<string, mixed>  $parameters
 * @return array{0: int, 1: string}
 */
function conOwnBenchmark(array $parameters): array
{
    $rendered = new BufferedOutput;
    renderUsing($rendered);

    try {
        $exitCode = Artisan::call('mongo-sync:benchmark', $parameters);
    } finally {
        renderUsing(null);
    }

    return [$exitCode, Artisan::output().$rendered->fetch()];
}

function conOwnRequireReplicaSet(): void
{
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if (! isset($hello['setName'])) {
        test()->markTestSkipped('Transactions need a replica set (set MONGO_PORT to the rs0 member, see docs/compatibility/test-matrix.md).');
    }
}

test('documents a model listener inserts during save are not the run\'s: never touched, never deleted', function () {
    ConListenerInsert::$listen = true;
    $commands = [];
    DB::connection('mongodb')->listen(function ($query) use (&$commands) {
        $commands[] = $query->sql;
    });

    [$exitCode] = conOwnBenchmark(['model' => ConListenerInsert::class, 'count' => 3]);

    $database = DB::connection('mongodb')->getDatabase();
    $left = $database->selectCollection('con_listener_inserts')->find()->toArray();
    $on = fn (string $command) => count(array_filter($commands, fn (string $sql) => str_starts_with($sql, '{ "'.$command.'" : "con_listener_inserts"')));
    expect($exitCode)->toBe(0)
        // the 3 listener documents survive, unchanged (never touched: no updated_at)
        ->and($left)->toHaveCount(3)
        ->and(array_map(fn ($document) => [$document->by ?? null, isset($document->updated_at)], $left))->toBe(array_fill(0, 3, ['listener', false]))
        ->and($database->selectCollection('con_listener_elsewhere')->countDocuments())->toBe(3)
        // the run updated and deleted only its own 3 documents
        ->and($on('update'))->toBe(3)
        ->and($on('delete'))->toBe(4);
});

test('inside a transaction the cleanup removes the documents a soft delete only trashed before the commit', function () {
    conOwnRequireReplicaSet();

    $exitCode = DB::connection('mongodb')->transaction(fn () => conOwnBenchmark(['model' => Soft::class, 'count' => 2])[0]);

    expect($exitCode)->toBe(0)
        ->and(DB::connection('mongodb')->getCollection('soft')->countDocuments())->toBe(0);
});

test('inside a transaction the cleanup removes the documents whose measured delete was cancelled', function () {
    conOwnRequireReplicaSet();

    $exitCode = DB::connection('mongodb')->transaction(fn () => conOwnBenchmark(['model' => ConSoftCancelled::class, 'count' => 2])[0]);

    expect($exitCode)->toBe(0)
        ->and(DB::connection('mongodb')->getCollection('con_soft_cancelled')->countDocuments())->toBe(0);
});
