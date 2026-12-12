<?php

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Connection;
use OfflineAgency\MongoAutoSync\Exceptions\ConstrainedWriteMissedException;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Relationships\SyncStamp;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Tests\Models\WrtTarget;

/*
 * The rule of the stamped target writes (SyncStamp::allows() / entryFor()), on the raw documents, for the pipeline
 * path and for the multi-step path of a Queryable Encryption collection: both must store the same copy and the same
 * entry. Each case starts from a target holding the copy of the source 'src' (EmbedsMany 'sources' and EmbedsOne
 * 'main_source'), its entries, and the copy and entry of another source that must never change.
 */

const SWR_E = 'aaaaaaaaaaaaaaaa';
const SWR_F = 'bbbbbbbbbbbbbbbb';

/**
 * Declare wrt_targets encrypted on $name (laravel-mongodb decides from the configuration only).
 */
function swrEncrypted(string $name = 'mongodb'): void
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
function swrTarget(ObjectId $id): array
{
    return (array) DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

/**
 * @param  array<string, mixed>|null  $entry  the stored entry of 'src' (m and id are added)
 */
function swrSeed(?array $entry): ObjectId
{
    $id = new ObjectId;
    $refs = [['m' => 'sources', 'id' => 'other', 'r' => 7, 'e' => SWR_F, 's' => 1]];
    foreach ($entry === null ? [] : ['sources', 'main_source'] as $method) {
        $refs[] = ['m' => $method, 'id' => 'src'] + $entry;
    }
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne([
        '_id' => $id,
        'name' => 'T',
        'sources' => [['ref_id' => 'src', 'name' => 'old'], ['ref_id' => 'other', 'name' => 'O']],
        'main_source' => ['ref_id' => 'src', 'name' => 'old'],
        MDModel::SYNC_REFS => $refs,
    ]);

    return $id;
}

/**
 * @return array<string, mixed>|null
 */
function swrEntry(array $target, string $method, string $id = 'src'): ?array
{
    foreach ($target[MDModel::SYNC_REFS] ?? [] as $entry) {
        if ($entry['m'] === $method && $entry['id'] === $id) {
            return $entry;
        }
    }

    return null;
}

beforeEach(function () {
    DB::connection('mongodb')->getCollection('wrt_targets')->drop();
});

afterEach(fn () => DB::purge('mongodb'));

dataset('swr paths', ['pipeline' => false, 'Queryable Encryption' => true]);

dataset('swr cases', [
    'no entry (a 4.1 copy), upsert' => [null, SyncStamp::PRESENT, 1, SWR_E, true],
    'no entry, removal' => [null, SyncStamp::REMOVED, 1, SWR_E, true],
    'no entry, deletion' => [null, SyncStamp::DELETED, 0, SWR_E, true],
    'present r3, upsert r2' => [['r' => 3, 'e' => SWR_E, 's' => 1], SyncStamp::PRESENT, 2, SWR_E, false],
    'present r3, upsert r3 (replay)' => [['r' => 3, 'e' => SWR_E, 's' => 1], SyncStamp::PRESENT, 3, SWR_E, true],
    'present r3, upsert r4' => [['r' => 3, 'e' => SWR_E, 's' => 1], SyncStamp::PRESENT, 4, SWR_E, true],
    'present r3, removal r2' => [['r' => 3, 'e' => SWR_E, 's' => 1], SyncStamp::REMOVED, 2, SWR_E, false],
    'present r3, removal r3' => [['r' => 3, 'e' => SWR_E, 's' => 1], SyncStamp::REMOVED, 3, SWR_E, true],
    'removed r3, upsert r3' => [['r' => 3, 'e' => SWR_E, 's' => 0], SyncStamp::PRESENT, 3, SWR_E, false],
    'removed r3, upsert r4' => [['r' => 3, 'e' => SWR_E, 's' => 0], SyncStamp::PRESENT, 4, SWR_E, true],
    'removed r3, removal r3 (replay)' => [['r' => 3, 'e' => SWR_E, 's' => 0], SyncStamp::REMOVED, 3, SWR_E, true],
    'removed r3, removal r2' => [['r' => 3, 'e' => SWR_E, 's' => 0], SyncStamp::REMOVED, 2, SWR_E, false],
    'deleted, upsert of the same incarnation' => [['r' => 3, 'e' => SWR_E, 's' => -1], SyncStamp::PRESENT, 9, SWR_E, false],
    'deleted, removal of the same incarnation' => [['r' => 3, 'e' => SWR_E, 's' => -1], SyncStamp::REMOVED, 9, SWR_E, false],
    'deleted, deletion again' => [['r' => 3, 'e' => SWR_E, 's' => -1], SyncStamp::DELETED, 0, SWR_F, true],
    'deleted, upsert of a new incarnation' => [['r' => 3, 'e' => SWR_E, 's' => -1], SyncStamp::PRESENT, 1, SWR_F, true],
    'present (new incarnation, E deleted), upsert of E' => [['r' => 1, 'e' => SWR_F, 's' => 1, 'd' => [SWR_E]], SyncStamp::PRESENT, 9, SWR_E, false],
    'present r5, upsert r1 of another incarnation' => [['r' => 5, 'e' => SWR_E, 's' => 1], SyncStamp::PRESENT, 1, SWR_F, true],
    'present r5, deletion of another incarnation' => [['r' => 5, 'e' => SWR_E, 's' => 1], SyncStamp::DELETED, 0, SWR_F, true],
    'present r2 without incarnation, upsert r1 without incarnation' => [['r' => 2, 'e' => null, 's' => 1], SyncStamp::PRESENT, 1, null, false],
    'present r2 without incarnation, upsert r3 without incarnation' => [['r' => 2, 'e' => null, 's' => 1], SyncStamp::PRESENT, 3, null, true],
]);

it('applies the stamp rule to the copy and the entry of the source only', function (?array $entry, int $state, int $revision, ?string $epoch, bool $applies, bool $encrypted) {
    $id = swrSeed($entry);
    if ($encrypted) {
        swrEncrypted();
    }
    $stamp = new SyncStamp($revision, $epoch, $state);
    $stored = $entry === null ? null : ['m' => 'sources', 'id' => 'src'] + $entry;
    expect($stamp->allows($stored))->toBe($applies);
    $model = new WrtTarget;
    $targets = TargetWriter::find($model, [(string) $id]);

    foreach (['sources' => true, 'main_source' => false] as $method => $isEM) {
        $state === SyncStamp::PRESENT
            ? TargetWriter::upsert($model, $targets, $method, ['ref_id' => 'src', 'name' => 'new'], $isEM, $stamp)
            : TargetWriter::remove($model, $targets, $method, 'src', ! $isEM, $isEM, $stamp);
    }

    $target = swrTarget($id);
    $copies = $applies
        ? ($state === SyncStamp::PRESENT ? [['ref_id' => 'src', 'name' => 'new'], ['ref_id' => 'other', 'name' => 'O']] : [['ref_id' => 'other', 'name' => 'O']])
        : [['ref_id' => 'src', 'name' => 'old'], ['ref_id' => 'other', 'name' => 'O']];
    $main = $applies ? ($state === SyncStamp::PRESENT ? ['ref_id' => 'src', 'name' => 'new'] : null) : ['ref_id' => 'src', 'name' => 'old'];
    expect($target['sources'])->toBe($copies)
        ->and($target['main_source'])->toBe($main)
        ->and($target['name'])->toBe('T')
        ->and(swrEntry($target, 'sources', 'other'))->toBe(['m' => 'sources', 'id' => 'other', 'r' => 7, 'e' => SWR_F, 's' => 1]);
    foreach (['sources', 'main_source'] as $method) {
        $before = $entry === null ? null : ['m' => $method, 'id' => 'src'] + $entry;
        expect(swrEntry($target, $method))->toBe($applies ? $stamp->entryFor($before, $method, 'src') : $before);
    }
})->with('swr cases')->with('swr paths');

it('writes the entry of a stamped copy once, whatever form of the source id names it', function (bool $encrypted) {
    $id = new ObjectId;
    $source = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T', 'sources' => []]);
    if ($encrypted) {
        swrEncrypted();
    }
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => (string) $source, 'name' => 'S'], true, new SyncStamp(1, SWR_E));
    TargetWriter::remove($model, TargetWriter::find($model, [(string) $id]), 'sources', $source, false, true, new SyncStamp(2, SWR_E, SyncStamp::REMOVED));
    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => (string) $source, 'name' => 'stale'], true, new SyncStamp(1, SWR_E));

    $target = swrTarget($id);
    expect($target['sources'])->toBe([])
        ->and($target[MDModel::SYNC_REFS])->toBe([['m' => 'sources', 'id' => (string) $source, 'r' => 2, 'e' => SWR_E, 's' => 0]]);
})->with('swr paths');

it('keeps the entry and the copy of a source whose id differs only by case under a case-insensitive collation', function (bool $encrypted) {
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => 'T',
        'sources' => [['ref_id' => 'ALPHA', 'name' => 'upper'], ['ref_id' => 'alpha', 'name' => 'lower']],
        MDModel::SYNC_REFS => [['m' => 'sources', 'id' => 'ALPHA', 'r' => 1, 'e' => SWR_F, 's' => 1], ['m' => 'sources', 'id' => 'alpha', 'r' => 1, 'e' => SWR_E, 's' => 1]],
    ]);
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
    if ($encrypted) {
        swrEncrypted();
    }
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'alpha', 'name' => 'lower v2'], true, new SyncStamp(2, SWR_E));

    $target = swrTarget($id);
    expect($target['sources'])->toBe([['ref_id' => 'ALPHA', 'name' => 'upper'], ['ref_id' => 'alpha', 'name' => 'lower v2']])
        ->and(swrEntry($target, 'sources', 'ALPHA'))->toBe(['m' => 'sources', 'id' => 'ALPHA', 'r' => 1, 'e' => SWR_F, 's' => 1])
        ->and(swrEntry($target, 'sources', 'alpha'))->toBe(['m' => 'sources', 'id' => 'alpha', 'r' => 2, 'e' => SWR_E, 's' => 1]);
})->with('swr paths');

it('claims the entry again when another writer of the source changed it between the read and the claim (encrypted)', function (int $concurrent, bool $written) {
    $id = swrSeed(['r' => 3, 'e' => SWR_E, 's' => 1]);
    swrEncrypted();
    $fired = false;
    TargetWriter::$beforeClaim = function () use (&$fired, $id, $concurrent) {
        if (! $fired) {
            $fired = true;
            DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $id], ['$set' => [MDModel::SYNC_REFS.'.$[x].r' => $concurrent]], ['arrayFilters' => [['x.m' => 'sources', 'x.id' => 'src']]]);
        }
    };
    $model = new WrtTarget;

    TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'src', 'name' => 'new'], true, new SyncStamp(5, SWR_E));

    $target = swrTarget($id);
    expect($fired)->toBeTrue()
        ->and(array_column($target['sources'], 'name', 'ref_id'))->toBe(['src' => $written ? 'new' : 'old', 'other' => 'O'])
        ->and(swrEntry($target, 'sources'))->toMatchArray(['r' => $written ? 5 : $concurrent]);
})->with(['an older writer' => [4, true], 'a newer writer' => [6, false]]);

it('gives up the conditional write of an encrypted target that keeps changing', function () {
    $id = swrSeed(['r' => 3, 'e' => SWR_E, 's' => 1]);
    swrEncrypted();
    $claims = 0;
    TargetWriter::$beforeClaim = function () use (&$claims, $id) {
        $claims++;
        DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $id], ['$inc' => [MDModel::SYNC_REFS.'.$[x].r' => 1]], ['arrayFilters' => [['x.m' => 'sources', 'x.id' => 'src']]]);
    };
    $model = new WrtTarget;

    expect(fn () => TargetWriter::upsert($model, TargetWriter::find($model, [(string) $id]), 'sources', ['ref_id' => 'src', 'name' => 'new'], true, new SyncStamp(100, SWR_E)))
        ->toThrow(ConstrainedWriteMissedException::class, 'changed 10 times');
    expect($claims)->toBe(10)
        ->and(swrTarget($id)['sources'][0]['name'])->toBe('old');
});

it('reports an encrypted target that left its scope before a stamped write', function () {
    $id = swrSeed(null);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $id], ['$set' => ['tenant' => 't1']]);
    WrtTarget::$scope = fn (EloquentBuilder $query) => $query->where('tenant', 't1');
    swrEncrypted();
    $model = new WrtTarget;
    $targets = TargetWriter::find($model, [(string) $id]);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $id], ['$set' => ['tenant' => 't2']]);

    expect(fn () => TargetWriter::upsert($model, $targets, 'sources', ['ref_id' => 'src', 'name' => 'new'], true, new SyncStamp(1, SWR_E)))
        ->toThrow(ConstrainedWriteMissedException::class);
    expect(swrTarget($id)['sources'][0]['name'])->toBe('old');
});

it('writes an encrypted target without the stamp under an unacknowledged write concern', function () {
    $config = config('database.connections.mongodb');
    $config['options'] = ['w' => 0] + ($config['options'] ?? []);
    config()->set('database.connections.mongodb_w0', $config);
    DB::purge('mongodb_w0');
    swrEncrypted('mongodb_w0');
    $id = swrSeed(['r' => 3, 'e' => SWR_E, 's' => 1]);
    $model = (new WrtTarget)->setConnection('mongodb_w0');
    $targets = TargetWriter::find($model, [(string) $id]);

    // older stamps: a conditional write would refuse them; w=0 writes them as without a stamp
    TargetWriter::upsert($model, $targets, 'main_source', ['ref_id' => 'src', 'name' => 'new'], false, new SyncStamp(1, SWR_E));
    TargetWriter::remove($model, $targets, 'sources', 'src', false, true, new SyncStamp(1, SWR_E, SyncStamp::REMOVED));

    $target = [];
    foreach (range(1, 50) as $attempt) {
        $target = swrTarget($id);
        if (($target['main_source']['name'] ?? null) === 'new' && count($target['sources']) === 1) {
            break;
        }
        usleep(20000);
    }
    expect($target['main_source'])->toBe(['ref_id' => 'src', 'name' => 'new'])
        ->and($target['sources'])->toBe([['ref_id' => 'other', 'name' => 'O']])
        ->and(swrEntry($target, 'sources'))->toMatchArray(['r' => 3, 's' => 1]);
})->after(fn () => DB::purge('mongodb_w0'));
