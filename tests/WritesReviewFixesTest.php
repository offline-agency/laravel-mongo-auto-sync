<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Connection;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * "Writes" – review of the integrated diff: result-shaping target scopes read id by id (P2-1), a collated scope
 * selects the target its collation matches and writes only that document (P2-2), Queryable Encryption collections
 * are written one document per update as laravel-mongodb does (P2-3), large id sets are chunked (P2-4).
 */

/**
 * @return array<string, mixed>|null
 */
function wrtReviewTarget(mixed $id): ?array
{
    $document = DB::connection('mongodb')->getCollection('wrt_targets')
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return $document === null ? null : (array) $document;
}

/**
 * @param  list<mixed>  $ids
 */
function wrtReviewInsertTargets(array $ids, array $values = []): void
{
    DB::connection('mongodb')->getCollection('wrt_targets')
        ->insertMany(array_map(fn ($id) => ['_id' => $id, 'name' => 'T', 'sources' => []] + $values, $ids));
}

/**
 * @param  list<string|int>  $refIds
 */
function wrtReviewStore(array $refIds, ?string $main = null): WrtSource
{
    return (new WrtSource)->storeWithSync(new Request, [
        'name' => 'S',
        'targets' => json_encode(array_map(fn ($id) => ['ref_id' => $id, 'name' => 'T'], $refIds)),
        'main' => $main === null ? '[]' : json_encode([['ref_id' => $main, 'name' => 'T']]),
    ]);
}

/**
 * @return list<mixed>
 */
function wrtReviewCopies(mixed $id): array
{
    return array_column(wrtReviewTarget($id)['sources'] ?? [], 'ref_id');
}

/**
 * Declare $collection encrypted on the test connection, as an autoEncryption config with an encryptedFieldsMap
 * does (the client itself is not changed: the decision of laravel-mongodb reads the configuration only).
 */
function wrtReviewFakeEncrypted(string $collection): void
{
    $connection = DB::connection('mongodb');
    $property = new ReflectionProperty(Connection::class, 'config');
    $config = $property->getValue($connection);
    $config['driver_options']['autoEncryption'] = ['keyVaultNamespace' => 'encryption.__keyVault', 'kmsProviders' => [], 'encryptedFieldsMap' => [$collection => ['fields' => []]]];
    $property->setValue($connection, $config);
}

function wrtReviewUpdateCommands(callable $operation): array
{
    $connection = DB::connection('mongodb');
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    try {
        $operation();
    } finally {
        $connection->disableQueryLog();
    }
    $commands = [];
    foreach ($connection->getQueryLog() as $entry) {
        $command = json_decode($entry['query'], true);
        $name = array_key_first($command);
        $collection = is_string($command[$name]) ? $command[$name] : '?';
        $commands[] = $name.' '.$collection.(isset($command['updates']) ? ' x'.count($command['updates']).(($command['updates'][0]['multi'] ?? false) ? ' multi' : ' single') : '');
    }
    $connection->flushQueryLog();

    return $commands;
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    WrtTarget::$scope = null;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

afterEach(function () {
    WrtTarget::$scope = null;
    DB::purge('mongodb');
});

// P2-1 ----------------------------------------------------------------------------------------------------------

it('syncs every target when the target scope shapes its result without the builder limit', function (Closure $scope, bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = $scope;
    $ids = [new ObjectId, new ObjectId, new ObjectId];
    wrtReviewInsertTargets($ids);

    $source = wrtReviewStore(array_map('strval', $ids));

    foreach ($ids as $id) {
        expect(wrtReviewCopies($id))->toBe([$source->id]);
    }
})->with([
    'limit through options()' => [fn (Builder $query) => $query->getQuery()->options(['limit' => 1])],
    'after-query callback' => [fn (Builder $query) => $query->afterQuery(fn ($models) => $models->take(1))],
])->with(['sync' => false, 'background' => true]);

it('reads the targets in one batch only for a plain filter', function (Closure $scope, ?string $reason) {
    WrtTarget::$scope = $scope;

    expect(IdBatch::fallbackReason(WrtTarget::query()))->toBe($reason);
})->with([
    'no scope' => [fn (Builder $query) => $query, null],
    'where' => [fn (Builder $query) => $query->where('tenant', 't1'), null],
    'limit option' => [fn (Builder $query) => $query->getQuery()->options(['limit' => 1]), 'its query uses limit'],
    'builder skip' => [fn (Builder $query) => $query->skip(1), 'its query uses skip'],
    'collation' => [fn (Builder $query) => $query->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]), 'its query uses collation'],
    'after-query callback' => [fn (Builder $query) => $query->afterQuery(fn ($models) => $models), 'its query has after-query callbacks'],
    '$where filter' => [fn (Builder $query) => $query->whereRaw(['$where' => 'true']), 'its filter uses $where'],
    'aggregation' => [fn (Builder $query) => $query->groupBy('name'), 'its query compiles to aggregate'],
]);

// P2-2 ----------------------------------------------------------------------------------------------------------

it('writes the target a case-insensitive collation matches', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = fn (Builder $query) => $query->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
    wrtReviewInsertTargets(['alpha']);

    $source = wrtReviewStore(['ALPHA'], 'ALPHA');

    expect(wrtReviewCopies('alpha'))->toBe([$source->id])
        ->and(wrtReviewTarget('alpha')['main_source']['ref_id'] ?? null)->toBe($source->id);
})->with(['sync' => false, 'background' => true]);

it('writes only the selected target when the collation matches another document too', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    WrtTarget::$scope = fn (Builder $query) => $query->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);
    wrtReviewInsertTargets(['alpha', 'ALPHA']);

    $source = wrtReviewStore(['ALPHA']);

    expect(wrtReviewCopies('ALPHA'))->toBe([$source->id])
        ->and(wrtReviewCopies('alpha'))->toBe([]);

    $source->updateWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => '[]']);

    expect(wrtReviewCopies('ALPHA'))->toBe([]);
})->with(['sync' => false, 'background' => true]);

// P2-3 ----------------------------------------------------------------------------------------------------------

it('writes an encrypted target collection one document per update', function () {
    $ids = [new ObjectId, new ObjectId];
    wrtReviewInsertTargets($ids);
    $source = wrtReviewStore([(string) $ids[0]]);
    wrtReviewFakeEncrypted('wrt_targets');

    $commands = wrtReviewUpdateCommands(fn () => $source->updateWithSync(new Request, ['name' => 'S', 'main' => '[]', 'targets' => json_encode([['ref_id' => (string) $ids[1], 'name' => 'T']])]));

    $targetUpdates = array_values(array_filter($commands, fn ($command) => str_starts_with($command, 'update wrt_targets')));
    expect($targetUpdates)->not->toBe([])
        ->and(array_filter($targetUpdates, fn ($command) => ! str_ends_with($command, 'x1 single')))->toBe([])
        ->and(wrtReviewCopies($ids[0]))->toBe([])
        ->and(wrtReviewCopies($ids[1]))->toBe([$source->id]);
});

it('keeps the multi-document write for a collection the encryption map does not declare', function () {
    $ids = [new ObjectId, new ObjectId];
    wrtReviewInsertTargets($ids);
    wrtReviewFakeEncrypted('other_collection');

    $commands = wrtReviewUpdateCommands(fn () => wrtReviewStore(array_map('strval', $ids)));

    expect(array_values(array_filter($commands, fn ($command) => str_starts_with($command, 'update wrt_targets'))))->toBe(['update wrt_targets x1 multi']);
});

// P2-4 ----------------------------------------------------------------------------------------------------------

it('chunks the reads and the writes of a large set of targets', function () {
    // 251 references: one more than a chunk (IdBatch::CHUNK_IDS = 250)
    $ids = array_map(fn () => new ObjectId, range(1, 251));
    wrtReviewInsertTargets($ids);

    $commands = wrtReviewUpdateCommands(fn () => wrtReviewStore(array_map('strval', $ids)));
    $counts = array_count_values(array_map(fn ($command) => explode(' x', $command)[0], $commands));

    expect($counts['find wrt_targets'])->toBe(2)
        ->and($counts['update wrt_targets'])->toBe(2)
        ->and(wrtReviewCopies($ids[0]))->toHaveCount(1)
        ->and(wrtReviewCopies($ids[250]))->toHaveCount(1);
});

it('splits the chunks by the byte size of the ids', function () {
    $long = fn (int $i) => str_pad((string) $i, 4000, 'x');
    $perChunk = intdiv(IdBatch::CHUNK_BYTES, 4000 + 13);
    $ids = array_map($long, range(1, $perChunk + 1));

    expect(IdBatch::chunks($ids))->toHaveCount(2)
        ->and(IdBatch::chunks($ids)[0])->toHaveCount($perChunk)
        ->and(IdBatch::chunks(array_slice($ids, 0, $perChunk)))->toHaveCount(1)
        ->and(IdBatch::chunks([]))->toBe([]);
});
