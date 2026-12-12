<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Database;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Laravel\Connection;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use Tests\Models\AnaCiSource;
use Tests\Models\AnaCiTarget;

/*
 * A collection created with a default collation compares string _ids with it: an `_id $in` read for "alpha" finds
 * the document stored as "ALPHA" under a case-insensitive collation, although the query has no collation option.
 * The batched reads (mongo-sync:analyse, target sync) must then read id by id, as the per-id lookup always did.
 */

beforeEach(function () {
    $database = DB::connection('mongodb')->getDatabase();
    // navigation and sub_items: the collections of the AnalyseFixtures/Healthy models the analyse test reads too
    foreach (['ana_ci_targets', 'ana_ci_sources', 'navigation', 'sub_items'] as $collection) {
        $database->dropCollection($collection);
    }
    $database->createCollection('ana_ci_targets', ['collation' => ['locale' => 'en', 'strength' => 2]]);
    IdBatch::flushCollations();
});

afterEach(function () {
    DB::connection('mongodb')->getDatabase()->dropCollection('ana_ci_targets');
    IdBatch::flushCollations();
});

/** @return array<string, mixed>|null */
function anaCiTarget(string $id): ?array
{
    $document = DB::connection('mongodb')->getCollection('ana_ci_targets')
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'], 'collation' => ['locale' => 'simple']]);

    return is_array($document) ? $document : null;
}

test('mongo-sync:analyse reads a target of a collection with a default collation as the per-reference read does', function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/AnalyseFixtures/Healthy');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\Healthy');
    config()->set('laravel-mongo-auto-sync.other_models', ['anaCiSource' => ['model_namespace' => 'Tests\Models']]);
    $source = new ObjectId;
    DB::connection('mongodb')->getCollection('ana_ci_targets')->insertMany([
        ['_id' => 'ALPHA', 'sources' => [['ref_id' => (string) $source]]],
        ['_id' => 'Beta', 'sources' => [['ref_id' => (string) $source]]],
    ]);
    DB::connection('mongodb')->getCollection('ana_ci_sources')->insertOne(['_id' => $source, 'targets' => [['ref_id' => 'alpha'], ['ref_id' => 'BETA']]]);

    $code = Artisan::call('mongo-sync:analyse');
    $output = Artisan::output();

    expect($output)->not->toContain('Target not found')
        ->toContain('Per-reference reads for Tests\Models\AnaCiTarget: its collection has a default collation.');
    expect($code)->toBe(0);
});

test('target sync writes the copy on the target its collection collation matches', function () {
    DB::connection('mongodb')->getCollection('ana_ci_targets')->insertOne(['_id' => 'ALPHA']);

    $source = (new AnaCiSource)->storeWithSync(new Request, ['targets' => json_encode([['ref_id' => 'alpha']])]);

    expect(anaCiTarget('ALPHA')['sources'] ?? null)->toBe([['ref_id' => (string) $source->id]]);
});

test('the default collation of a collection is read once per run and a simple one keeps the batch', function () {
    $connection = DB::connection('mongodb');
    $connection->getDatabase()->dropCollection('ana_ci_targets');
    $connection->getDatabase()->createCollection('ana_ci_targets', ['collation' => ['locale' => 'simple']]);
    IdBatch::flushCollations();

    expect(IdBatch::fallbackReason(AnaCiTarget::query()))->toBeNull();

    // cached: the collation of the collection created afterwards is not seen until the cache is flushed
    $connection->getDatabase()->dropCollection('ana_ci_targets');
    $connection->getDatabase()->createCollection('ana_ci_targets', ['collation' => ['locale' => 'fr']]);
    expect(IdBatch::fallbackReason(AnaCiTarget::query()))->toBeNull();

    IdBatch::flushCollations();
    expect(IdBatch::fallbackReason(AnaCiTarget::query()))->toBe('its collection has a default collation');
});

test('a collection that does not exist yet has no default collation and is not cached', function () {
    DB::connection('mongodb')->getDatabase()->dropCollection('ana_ci_targets');

    expect(IdBatch::fallbackReason(AnaCiTarget::query()))->toBeNull();

    DB::connection('mongodb')->getDatabase()->createCollection('ana_ci_targets', ['collation' => ['locale' => 'en', 'strength' => 1]]);
    expect(IdBatch::fallbackReason(AnaCiTarget::query()))->toBe('its collection has a default collation');
});

test('a default collation that cannot be read (no listCollections privilege, network) keeps the per-id path and is cached', function () {
    $database = Mockery::mock(Database::class);
    $database->shouldReceive('listCollections')->once()
        ->andThrow(new CommandException('not authorized on unittest to execute command { listCollections: 1 }', 13));
    // the test connection, whose database refuses listCollections
    $connection = new class(DB::connection('mongodb')->getConfig(), $database) extends Connection
    {
        public function __construct(array $config, private Database $denied)
        {
            parent::__construct($config);
        }

        public function getDatabase(?string $name = null): Database
        {
            return $this->denied;
        }
    };
    $query = function () use ($connection) {
        $query = AnaCiTarget::query();
        $query->getQuery()->connection = $connection;

        return $query;
    };

    expect(IdBatch::fallbackReason($query()))->toBe('the default collation of its collection cannot be read');
    // cached: the failing command is not sent again for the same collection
    expect(IdBatch::fallbackReason($query()))->toBe('the default collation of its collection cannot be read');
});
