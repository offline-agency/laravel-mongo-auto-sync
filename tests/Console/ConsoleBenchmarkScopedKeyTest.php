<?php

/*
 * mongo-sync:benchmark must read, update and delete only the documents it inserted, identified by their exact stored
 * _id: never by the model key (which can repeat across tenants) and never without the model's global scopes.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Models\ConInvalidCollection;
use Tests\Models\ConPlainDefaultKey;
use Tests\Models\ConSqlModel;
use Tests\Models\ConTenantKey;
use Tests\Models\ConTenantSoftKey;
use Tests\Models\Navigation;

use function Termwind\renderUsing;

const CON_SCOPED_COLLECTIONS = ['con_tenant_keys', 'con_tenant_soft_keys', 'con_plain_default_keys'];

beforeEach(function () {
    foreach (CON_SCOPED_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getCollection($collection)->deleteMany([]);
    }
    ConTenantKey::$tenant = 'a';
    ConTenantKey::$next = 0;
});

afterEach(function () {
    foreach (CON_SCOPED_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getCollection($collection)->deleteMany([]);
    }
});

/**
 * @param  array<string, mixed>  $parameters
 * @return array{0: int, 1: string}
 */
function conScopedBenchmark(array $parameters): array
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

/**
 * Documents of another tenant (and one of the same tenant) inserted directly, with the codes the benchmark is about
 * to generate. The raw documents are returned as stored.
 *
 * @return list<array<string, mixed>>
 */
function conScopedPreexisting(string $collection): array
{
    $stamp = new UTCDateTime(1_000_000);
    $documents = [
        ['_id' => new ObjectId, 'tenant' => 'b', 'code' => 'K1', 'updated_at' => $stamp, 'created_at' => $stamp],
        ['_id' => new ObjectId, 'tenant' => 'b', 'code' => 'K2', 'updated_at' => $stamp, 'created_at' => $stamp],
        ['_id' => new ObjectId, 'tenant' => 'a', 'code' => 'K9', 'updated_at' => $stamp, 'created_at' => $stamp],
    ];
    DB::connection('mongodb')->getCollection($collection)->insertMany($documents);

    return $documents;
}

/**
 * @return list<array<string, mixed>>
 */
function conScopedRaw(string $collection): array
{
    return DB::connection('mongodb')->getCollection($collection)
        ->find([], ['sort' => ['code' => 1, 'tenant' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])
        ->toArray();
}

test('the benchmark refuses a model keyed by a field that can repeat across tenants, before writing anything', function (string $class, string $collection) {
    $before = conScopedPreexisting($collection);

    [$exitCode, $output] = conScopedBenchmark(['model' => $class, 'count' => 2]);

    // the model's own update and delete would select by code: K1 / K2 of tenant b would be written too
    expect($exitCode)->toBe(1)
        ->and($output)->toContain("keyed by 'code'")
        ->and(ConTenantKey::$next)->toBe(0);

    $expected = $before;
    usort($expected, fn ($x, $y) => [$x['code'], $x['tenant']] <=> [$y['code'], $y['tenant']]);
    expect(conScopedRaw($collection))->toEqual($expected);
})->with([
    'tenant-scoped key' => [ConTenantKey::class, 'con_tenant_keys'],
    'tenant-scoped key with SoftDeletes' => [ConTenantSoftKey::class, 'con_tenant_soft_keys'],
]);

test('a document whose _id the run tried to insert again is not the run\'s and survives the cleanup', function () {
    $existing = new ObjectId;
    DB::connection('mongodb')->getCollection('con_plain_default_keys')->insertOne(['_id' => $existing, 'name' => 'pre-existing']);
    $saved = 0;
    ConPlainDefaultKey::creating(function (ConPlainDefaultKey $model) use (&$saved, $existing) {
        if (++$saved === 2) {
            $model->setAttribute('id', $existing);   // the second insert fails with a duplicate key
        }
    });

    try {
        expect(fn () => conScopedBenchmark(['model' => ConPlainDefaultKey::class, 'count' => 3]))
            ->toThrow(BulkWriteException::class);
    } finally {
        ConPlainDefaultKey::flushEventListeners();
    }

    // the first inserted document is removed, the pre-existing one with the duplicated _id is not
    expect(conScopedRaw('con_plain_default_keys'))->toEqual([['_id' => $existing, 'name' => 'pre-existing']]);
});

test('the update and delete of an MDModel are pinned to the exact _id: hexadecimal-string twins are not written', function () {
    $collection = DB::connection('mongodb')->getCollection((new Navigation)->getTable());
    $collection->deleteMany([]);
    $stamp = new UTCDateTime(1_000_000);
    // the ids the run will insert are chosen in advance, and their string twins exist before it starts
    $ids = [new ObjectId, new ObjectId];
    foreach ($ids as $id) {
        $collection->insertOne(['_id' => (string) $id, 'code' => 'twin', 'updated_at' => $stamp]);
    }
    $next = 0;
    Navigation::creating(function (Navigation $model) use ($ids, &$next) {
        $model->setAttribute('id', $ids[$next++]);
    });

    try {
        [$exitCode] = conScopedBenchmark(['model' => Navigation::class, 'count' => 2]);
    } finally {
        Navigation::flushEventListeners();
    }

    $twins = $collection->find([], ['typeMap' => ['root' => 'array']])->toArray();
    expect($exitCode)->toBe(0)
        ->and($twins)->toHaveCount(2);
    foreach ($twins as $twin) {
        expect($twin['_id'])->toBeString()
            ->and($twin['code'])->toBe('twin')
            ->and($twin['updated_at'])->toEqual($stamp);
    }
    $collection->deleteMany([]);
});

test('the cleanup keeps the hexadecimal-string twin of an inserted ObjectId', function () {
    $collection = DB::connection('mongodb')->getCollection('con_plain_default_keys');
    $ids = [new ObjectId, new ObjectId];
    foreach ($ids as $id) {
        $collection->insertOne(['_id' => (string) $id, 'twin' => true]);
    }
    $next = 0;
    ConPlainDefaultKey::creating(function (ConPlainDefaultKey $model) use ($ids, &$next) {
        $model->setAttribute('id', $ids[$next++]);
    });

    try {
        [$exitCode] = conScopedBenchmark(['model' => ConPlainDefaultKey::class, 'count' => 2]);
    } finally {
        ConPlainDefaultKey::flushEventListeners();
    }

    expect($exitCode)->toBe(0)
        ->and(conScopedRaw('con_plain_default_keys'))->toEqual([
            ['_id' => (string) $ids[0], 'twin' => true],
            ['_id' => (string) $ids[1], 'twin' => true],
        ]);
});

test('an insert command that fails records nothing and the cleanup deletes nothing', function () {
    expect(fn () => conScopedBenchmark(['model' => ConInvalidCollection::class, 'count' => 1]))
        ->toThrow(RuntimeException::class, 'Invalid collection name');
});

test('the benchmark refuses a model that is not stored in MongoDB', function () {
    config()->set('database.connections.con_sql', ['driver' => 'sqlite', 'database' => ':memory:']);

    [$exitCode, $output] = conScopedBenchmark(['model' => ConSqlModel::class, 'count' => 1]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('MongoDB');
});
