<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\WrtMiniSource;
use Tests\Models\WrtSource;

/*
 * "Writes" – item 6: SyncTargetJob carries the data that rebuilds the mini model, nothing more.
 */

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    $this->target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $this->target, 'name' => 'T', 'sources' => []]);
});

it('serialises only the relation keys and the target_additional_data of the mini model', function () {
    Queue::fake();
    $relation = (new WrtSource)->getMongoRelation()['targets'];

    (new WrtSource)->storeWithSync(new Request, [
        'name' => 'S',
        'main' => '[]',
        'targets' => json_encode([['ref_id' => (string) $this->target, 'name' => 'T']]),
    ], [], [
        WrtMiniSource::class => ['name' => 'from the request', 'not_an_item' => 'x'],
        'Another\\MiniModel' => ['name' => 'other relation'],
        'api_token' => 'secret',
    ]);

    Queue::assertPushed(SyncTargetJob::class, function (SyncTargetJob $job) use ($relation) {
        expect($job->relation)->toBe([
            'modelTarget' => $relation['modelTarget'],
            'methodOnTarget' => $relation['methodOnTarget'],
            'modelOnTarget' => $relation['modelOnTarget'],
            'typeOnTarget' => $relation['typeOnTarget'],
        ])
            ->and($job->targetAdditionalData)->toBe([WrtMiniSource::class => ['name' => 'from the request']])
            ->and($job->requestData)->toBe([])
            ->and(serialize($job))->not->toContain('secret')->not->toContain('other relation')->not->toContain('not_an_item');

        return true;
    });
});

it('builds the mini model with the target_additional_data it carries', function () {
    (new WrtSource)->storeWithSync(new Request, [
        'name' => 'S',
        'main' => '[]',
        'targets' => json_encode([['ref_id' => (string) $this->target, 'name' => 'T']]),
    ], [], [WrtMiniSource::class => ['name' => 'from the request'], 'api_token' => 'secret']);

    $raw = DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $this->target], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    expect($raw['sources'][0]['name'])->toBe('from the request');
});
