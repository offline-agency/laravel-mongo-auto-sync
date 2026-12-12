<?php

/*
 * mongo-sync:benchmark on a connection with a table prefix: the insert commands name the prefixed (physical)
 * collection, so the documents the run inserts are recorded, read, updated, deleted and cleaned up there. A run that
 * cannot record the documents it inserted fails instead of reporting a benchmark of nothing.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Models\ConPrefixedKey;
use Tests\Models\ConUnrecordedInsert;

use function Termwind\renderUsing;

const CON_PREFIX_COLLECTIONS = ['cpfx_con_prefixed_keys', 'con_prefixed_keys', 'con_unrecorded_inserts', 'con_unrecorded_elsewhere'];

beforeEach(function () {
    config()->set('database.connections.con_prefixed', ['name' => 'con_prefixed', 'prefix' => 'cpfx_'] + config('database.connections.mongodb'));
    DB::purge('con_prefixed');
    ConPrefixedKey::$testConnection = 'con_prefixed';
    foreach (CON_PREFIX_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getDatabase()->dropCollection($collection);
    }
});

afterEach(function () {
    ConPrefixedKey::$testConnection = null;
    foreach (CON_PREFIX_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getDatabase()->dropCollection($collection);
    }
    DB::purge('con_prefixed');
});

/**
 * @param  array<string, mixed>  $parameters
 * @return array{0: int, 1: string}
 */
function conPrefixBenchmark(array $parameters): array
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

test('on a prefixed connection the benchmark writes and cleans up only its own documents in the prefixed collection', function () {
    $database = DB::connection('mongodb')->getDatabase();
    $keep = new ObjectId;
    $database->selectCollection('cpfx_con_prefixed_keys')->insertOne(['_id' => $keep, 'name' => 'kept']);
    $database->selectCollection('con_prefixed_keys')->insertOne(['_id' => new ObjectId, 'name' => 'unprefixed']);

    $commands = [];
    DB::connection('con_prefixed')->listen(function ($query) use (&$commands) {
        $commands[] = $query->sql;
    });
    [$exitCode, $output] = conPrefixBenchmark(['model' => ConPrefixedKey::class, 'count' => 3]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Delete')
        ->and($database->selectCollection('cpfx_con_prefixed_keys')->find()->toArray())->toHaveCount(1)
        ->and((string) $database->selectCollection('cpfx_con_prefixed_keys')->findOne()?->_id)->toBe((string) $keep)
        ->and($database->selectCollection('con_prefixed_keys')->countDocuments())->toBe(1);
    // the read, update and delete phases ran on the inserted documents in the prefixed collection: 3 updates, and
    // 3 deletes plus the cleanup
    $on = fn (string $command) => count(array_filter($commands, fn (string $sql) => str_starts_with($sql, '{ "'.$command.'" : "cpfx_con_prefixed_keys"')));
    expect($on('find'))->toBe(4)
        ->and($on('update'))->toBe(3)
        ->and($on('delete'))->toBe(4);
});

test('a run whose inserts succeed but cannot be recorded fails and reports what it could not clean up', function () {
    [$exitCode, $output] = conPrefixBenchmark(['model' => ConUnrecordedInsert::class, 'count' => 2]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('recorded the _id of 0 of the 2 documents saved in')
        ->and($output)->not->toContain('Delete');
});
