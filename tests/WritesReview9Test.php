<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Connection;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – ninth review of the integrated diff: the copies of a source on a target are compared by their exact
 * ref_id, whatever collation the write runs with (a scope's, or the collection's default): two sources whose ids
 * differ only by case keep their own copies.
 */

const WRT_REV9_CI = ['locale' => 'en', 'strength' => 2];

/**
 * @return array<string, mixed>
 */
function wrtRev9Target(ObjectId $id): array
{
    return (array) DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

/**
 * A target holding the copies of the sources "alpha" and "ALPHA" (and "alpha" as its main source), in a collection
 * with a case-insensitive default collation or read through a scope with one.
 */
function wrtRev9Setup(string $collation): ObjectId
{
    if ($collation === 'collection default') {
        DB::connection('mongodb')->getMongoDB()->createCollection('wrt_targets', ['collation' => WRT_REV9_CI]);
    } else {
        WrtTarget::$scope = fn (EloquentBuilder $query) => $query->getQuery()->options(['collation' => WRT_REV9_CI]);
    }
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne([
        '_id' => $id,
        'name' => 'T',
        'sources' => [['ref_id' => 'alpha', 'name' => 'lower'], ['ref_id' => 'ALPHA', 'name' => 'upper']],
        'main_source' => ['ref_id' => 'ALPHA', 'name' => 'upper'],
    ]);

    return $id;
}

function wrtRev9FakeEncrypted(): void
{
    $connection = DB::connection('mongodb');
    $property = new ReflectionProperty(Connection::class, 'config');
    $config = $property->getValue($connection);
    $config['driver_options']['autoEncryption'] = ['keyVaultNamespace' => 'encryption.__keyVault', 'kmsProviders' => [], 'encryptedFieldsMap' => ['wrt_targets' => ['fields' => []]]];
    $property->setValue($connection, $config);
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    WrtSource::$scope = null;
});

afterEach(function () {
    WrtTarget::$scope = null;
    WrtSource::$scope = null;
    DB::purge('mongodb');
});

dataset('wrt rev9 collations', ['collection default', 'scope']);
dataset('wrt rev9 paths', ['pipeline' => false, 'encrypted' => true]);

it('removes only the copy of the source with the exact id', function (string $collation, bool $encrypted) {
    $id = wrtRev9Setup($collation);
    if ($encrypted) {
        wrtRev9FakeEncrypted();
    }
    $model = new WrtTarget;

    TargetWriter::remove($model, TargetWriter::find($model, [(string) $id]), 'sources', 'alpha', false, true);

    expect(array_column(wrtRev9Target($id)['sources'], 'ref_id'))->toBe(['ALPHA']);
})->with('wrt rev9 collations')->with('wrt rev9 paths');

it('keeps the EmbedsOne copy of another source when removing', function (string $collation) {
    $id = wrtRev9Setup($collation);
    $model = new WrtTarget;

    TargetWriter::remove($model, TargetWriter::find($model, [(string) $id]), 'main_source', 'alpha', true, false);

    expect(wrtRev9Target($id)['main_source'])->toBe(['ref_id' => 'ALPHA', 'name' => 'upper']);
})->with('wrt rev9 collations');

it('replaces only the copy of the source with the exact id', function (string $collation, bool $encrypted) {
    $id = wrtRev9Setup($collation);
    if ($encrypted) {
        wrtRev9FakeEncrypted();
    }
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'alpha', 'name' => 'lower v2'], true);

    $copies = wrtRev9Target($id)['sources'];
    usort($copies, fn ($a, $b) => strcmp($a['ref_id'], $b['ref_id']));
    expect($copies)->toBe([['ref_id' => 'ALPHA', 'name' => 'upper'], ['ref_id' => 'alpha', 'name' => 'lower v2']]);
})->with('wrt rev9 collations')->with('wrt rev9 paths');

it('adds the copy of a source when another source with the same id in another case is there', function (string $collation, bool $encrypted) {
    $id = wrtRev9Setup($collation);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $id], ['$set' => ['sources' => [['ref_id' => 'ALPHA', 'name' => 'upper']]]]);
    if ($encrypted) {
        wrtRev9FakeEncrypted();
    }
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'alpha', 'name' => 'lower'], true);

    expect(array_column(wrtRev9Target($id)['sources'], 'ref_id'))->toBe(['ALPHA', 'alpha']);
})->with('wrt rev9 collations')->with('wrt rev9 paths');

it('runs SyncTargetJob on the source with the exact id', function () {
    // a source collection cannot hold "alpha" and "ALPHA" under a case-insensitive default collation (its _id index
    // uses it): the source scope brings the collation here
    WrtSource::$scope = fn (EloquentBuilder $query) => $query->getQuery()->options(['collation' => WRT_REV9_CI]);
    $id = wrtRev9Setup('collection default');
    // ALPHA first: in natural order, a case-insensitive read of "alpha" returns it first
    DB::connection('mongodb')->getCollection('wrt_sources')->insertMany([
        ['_id' => 'ALPHA', 'name' => 'upper', 'targets' => [], 'main' => null],
        ['_id' => 'alpha', 'name' => 'lower v2', 'targets' => [['ref_id' => (string) $id, 'name' => 'T']], 'main' => null],
    ]);
    $relation = (new WrtSource)->getMongoRelation()['targets'];

    (new SyncTargetJob(WrtSource::class, 'alpha', 'targets', $relation, [(string) $id]))->handle();

    $copies = wrtRev9Target($id)['sources'];
    usort($copies, fn ($a, $b) => strcmp($a['ref_id'], $b['ref_id']));
    expect(array_column($copies, 'name', 'ref_id'))->toBe(['ALPHA' => 'upper', 'alpha' => 'lower v2']);
})->after(fn () => WrtSource::$scope = null);
