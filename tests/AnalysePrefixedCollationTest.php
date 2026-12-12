<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use Tests\Models\AnaPfxSource;
use Tests\Models\AnaPfxTarget;

/*
 * On a connection with a table prefix the collection of AnaPfxTarget is pfx_ana_ci_targets: the default collation
 * is read from that collection, not from ana_ci_targets (which exists here without a collation).
 */

beforeEach(function () {
    config()->set('database.connections.ana_prefixed', ['name' => 'ana_prefixed', 'prefix' => 'pfx_'] + config('database.connections.mongodb'));
    DB::purge('ana_prefixed');
    AnaPfxSource::$testConnection = AnaPfxTarget::$testConnection = 'ana_prefixed';
    $database = DB::connection('mongodb')->getDatabase();
    // navigation and sub_items: the collections of the AnalyseFixtures/Healthy models the analyse test reads too
    foreach (['ana_ci_targets', 'ana_ci_sources', 'pfx_ana_ci_targets', 'pfx_ana_ci_sources', 'navigation', 'sub_items'] as $collection) {
        $database->dropCollection($collection);
    }
    $database->createCollection('ana_ci_targets');
    IdBatch::flushCollations();
});

afterEach(function () {
    AnaPfxSource::$testConnection = AnaPfxTarget::$testConnection = null;
    $database = DB::connection('mongodb')->getDatabase();
    foreach (['ana_ci_targets', 'ana_ci_sources', 'pfx_ana_ci_targets', 'pfx_ana_ci_sources'] as $collection) {
        $database->dropCollection($collection);
    }
    IdBatch::flushCollations();
});

function anaPfxCreateCollated(): void
{
    DB::connection('mongodb')->getDatabase()->createCollection('pfx_ana_ci_targets', ['collation' => ['locale' => 'en', 'strength' => 2]]);
}

test('the default collation is read from the prefixed collection', function () {
    anaPfxCreateCollated();

    expect(IdBatch::fallbackReason(AnaPfxTarget::query()))->toBe('its collection has a default collation');
});

test('a prefixed collection that does not exist yet is not cached, even when the unprefixed one exists', function () {
    expect(IdBatch::fallbackReason(AnaPfxTarget::query()))->toBeNull();

    anaPfxCreateCollated();

    expect(IdBatch::fallbackReason(AnaPfxTarget::query()))->toBe('its collection has a default collation');
});

test('target sync on a prefixed connection writes the target its collection collation matches', function () {
    anaPfxCreateCollated();
    DB::connection('mongodb')->getCollection('pfx_ana_ci_targets')->insertOne(['_id' => 'ALPHA']);

    $source = (new AnaPfxSource)->storeWithSync(new Request, ['targets' => json_encode([['ref_id' => 'alpha']])]);

    $target = DB::connection('mongodb')->getCollection('pfx_ana_ci_targets')
        ->findOne(['_id' => 'ALPHA'], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'], 'collation' => ['locale' => 'simple']]);
    expect($target['sources'] ?? null)->toBe([['ref_id' => (string) $source->id]]);
});

test('mongo-sync:analyse on a prefixed connection finds the target its collection collation matches', function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/AnalyseFixtures/Healthy');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\Healthy');
    config()->set('laravel-mongo-auto-sync.other_models', ['anaPfxSource' => ['model_namespace' => 'Tests\Models']]);
    anaPfxCreateCollated();
    $source = new ObjectId;
    DB::connection('mongodb')->getCollection('pfx_ana_ci_targets')->insertOne(['_id' => 'ALPHA', 'sources' => [['ref_id' => (string) $source]]]);
    DB::connection('mongodb')->getCollection('pfx_ana_ci_sources')->insertOne(['_id' => $source, 'targets' => [['ref_id' => 'alpha']]]);

    $code = Artisan::call('mongo-sync:analyse');
    $output = Artisan::output();

    expect($output)->not->toContain('Target not found')
        ->toContain('Per-reference reads for Tests\Models\AnaPfxTarget: its collection has a default collation.');
    expect($code)->toBe(0);
});
