<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Connection;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * On a collection laravel-mongodb sees as encrypted (Queryable Encryption: no update pipelines), the EmbedsMany copy
 * of a source was replaced by a $pull then a $push: an update of the source moved its copy to the END of every list
 * that holds it. The copy is now replaced in place (positional update with an array filter), as the pipeline path
 * does since the fix of EmbedsManyCopyOrderTest.
 */

/**
 * Declare wrt_targets encrypted on the test connection (laravel-mongodb decides from the configuration only).
 */
function encOrderFakeEncrypted(): void
{
    $connection = DB::connection('mongodb');
    $property = new ReflectionProperty(Connection::class, 'config');
    $config = $property->getValue($connection);
    $config['driver_options']['autoEncryption'] = ['keyVaultNamespace' => 'encryption.__keyVault', 'kmsProviders' => [], 'encryptedFieldsMap' => ['wrt_targets' => ['fields' => []]]];
    $property->setValue($connection, $config);
}

/**
 * @return list<string> "ref_id:name" of the copies of the target, in stored order
 */
function encOrderCopies(ObjectId $id): array
{
    $target = DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return array_map(fn (array $copy) => $copy['ref_id'].':'.$copy['name'], $target['sources'] ?? []);
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

afterEach(fn () => DB::purge('mongodb'));

it('keeps the position of the copy on an encrypted target (TargetWriter)', function () {
    encOrderFakeEncrypted();
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => [
        ['ref_id' => 'first', 'name' => 'F'], ['ref_id' => 'second', 'name' => 'S'], ['ref_id' => 'third', 'name' => 'T'],
    ]]);
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'second', 'name' => 'S2'], true);

    expect(encOrderCopies($id))->toBe(['first:F', 'second:S2', 'third:T']);
});

it('still appends the copy of a source the encrypted list does not hold', function () {
    encOrderFakeEncrypted();
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => [['ref_id' => 'first', 'name' => 'F']]]);
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'new', 'name' => 'N'], true);

    expect(encOrderCopies($id))->toBe(['first:F', 'new:N']);
});

it('keeps the position of the copy when the source is updated through updateWithSync on an encrypted target', function () {
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T']);
    $sources = [];
    foreach (['A', 'B', 'C'] as $name) {
        $sources[$name] = (new WrtSource)->storeWithSync(new Request(['name' => $name, 'main' => '[]', 'targets' => json_encode([['ref_id' => (string) $id, 'name' => 'T']])]));
    }
    encOrderFakeEncrypted();

    $sources['A']->updateWithSync(new Request, ['name' => 'A2'], ['request_type' => 'partial']);

    expect(encOrderCopies($id))->toBe([$sources['A']->id.':A2', $sources['B']->id.':B', $sources['C']->id.':C']);
});

it('keeps the position of the copy on an encrypted target with an unacknowledged write concern', function () {
    $config = config('database.connections.mongodb');
    $config['options'] = ['w' => 0] + ($config['options'] ?? []);
    config()->set('database.connections.mongodb_w0', $config);
    DB::purge('mongodb_w0');
    $connection = DB::connection('mongodb_w0');
    $property = new ReflectionProperty(Connection::class, 'config');
    $settings = $property->getValue($connection);
    $settings['driver_options']['autoEncryption'] = ['keyVaultNamespace' => 'encryption.__keyVault', 'kmsProviders' => [], 'encryptedFieldsMap' => ['wrt_targets' => ['fields' => []]]];
    $property->setValue($connection, $settings);
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => [
        ['ref_id' => 'first', 'name' => 'F'], ['ref_id' => 'second', 'name' => 'S'], ['ref_id' => 'third', 'name' => 'T'],
    ]]);
    $model = (new WrtTarget)->setConnection('mongodb_w0');

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'second', 'name' => 'S2'], true);

    // w=0: the server acknowledges nothing, the result is polled (no ordering assumption beyond eventual visibility)
    $copies = [];
    foreach (range(1, 50) as $attempt) {
        if (($copies = encOrderCopies($id)) === ['first:F', 'second:S2', 'third:T']) {
            break;
        }
        usleep(20000);
    }
    expect($copies)->toBe(['first:F', 'second:S2', 'third:T']);
})->after(fn () => DB::purge('mongodb_w0'));
