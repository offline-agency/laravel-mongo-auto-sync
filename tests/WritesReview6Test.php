<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Connection;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Tests\Models\WrtTarget;

/*
 * "Writes" – sixth review of the integrated diff: the multi-step EmbedsMany upsert of an encrypted target
 * collection checks the scope once, on its first step, so its own first step cannot take the target out of a scope
 * that reads the synced list (whereNull('sources')).
 */

/**
 * Declare wrt_targets encrypted on the test connection, as an autoEncryption config with an encryptedFieldsMap does
 * (laravel-mongodb decides from the configuration only).
 */
function wrtRev6FakeEncrypted(string $name = 'mongodb'): void
{
    $connection = DB::connection($name);
    $property = new ReflectionProperty(Connection::class, 'config');
    $config = $property->getValue($connection);
    $config['driver_options']['autoEncryption'] = ['keyVaultNamespace' => 'encryption.__keyVault', 'kmsProviders' => [], 'encryptedFieldsMap' => ['wrt_targets' => ['fields' => []]]];
    $property->setValue($connection, $config);
}

/**
 * @return array<string, mixed>
 */
function wrtRev6Target(ObjectId $id): array
{
    return (array) DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

beforeEach(function () {
    DB::connection('mongodb')->getCollection('wrt_targets')->drop();
    WrtTarget::$scope = null;
});

afterEach(function () {
    WrtTarget::$scope = null;
    DB::purge('mongodb');
});

it('writes the copy on a target whose scope reads the synced list', function (bool $encrypted, mixed $stored) {
    if ($encrypted) {
        wrtRev6FakeEncrypted();
    }
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T'] + ($stored === 'missing' ? [] : ['sources' => $stored]));
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->whereNull('sources');
    $model = new WrtTarget;
    $targets = TargetWriter::find($model, [(string) $id]);
    expect($targets)->toHaveCount(1);

    TargetWriter::upsert($model, $targets, 'sources', ['ref_id' => 'source-1', 'name' => 'S'], true);

    expect(wrtRev6Target($id)['sources'])->toBe([['ref_id' => 'source-1', 'name' => 'S']]);
})->with(['encrypted' => true, 'not encrypted (one pipeline update)' => false])->with(['null list' => [null], 'missing list' => ['missing']]);

it('replaces the copy of the source on an encrypted target that holds a list', function () {
    wrtRev6FakeEncrypted();
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => [['ref_id' => 'source-1', 'name' => 'old'], ['ref_id' => 'other', 'name' => 'O']]]);
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'source-1', 'name' => 'new'], true);

    // replaced in place (array filter): the position of the copy is kept
    expect(wrtRev6Target($id)['sources'])->toBe([['ref_id' => 'source-1', 'name' => 'new'], ['ref_id' => 'other', 'name' => 'O']]);
});

it('still reports an encrypted target that left the scope before the first step', function (mixed $stored) {
    wrtRev6FakeEncrypted();
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'tenant' => 't1', 'sources' => $stored]);
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->where('tenant', 't1');
    $model = new WrtTarget;
    $targets = TargetWriter::find($model, [(string) $id]);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $id], ['$set' => ['tenant' => 't2']]);

    expect(fn () => TargetWriter::upsert($model, $targets, 'sources', ['ref_id' => 'source-1', 'name' => 'S'], true))
        ->toThrow(ConstrainedWriteMissedException::class);

    expect(wrtRev6Target($id)['sources'])->toBe($stored ?? null);
})->with(['null list' => [null], 'list' => [[['ref_id' => 'other', 'name' => 'O']]]]);

it('writes the copy on an encrypted target with an unacknowledged write concern', function () {
    $config = config('database.connections.mongodb');
    $config['options'] = ['w' => 0] + ($config['options'] ?? []);
    config()->set('database.connections.mongodb_w0', $config);
    DB::purge('mongodb_w0');
    wrtRev6FakeEncrypted('mongodb_w0');
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => null]);
    $model = (new WrtTarget)->setConnection('mongodb_w0');

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'source-1', 'name' => 'S'], true);

    $written = false;
    foreach (range(1, 50) as $attempt) {
        if (($written = (wrtRev6Target($id)['sources'] ?? null) === [['ref_id' => 'source-1', 'name' => 'S']])) {
            break;
        }
        usleep(20000);
    }
    expect($written)->toBeTrue();
})->after(fn () => DB::purge('mongodb_w0'));
