<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException;
use Tests\Models\WrtMiniSource;
use Tests\Models\WrtSource;

/*
 * "Writes" – review of the per-call state of storeWithSync() / updateWithSync(): the request, its options and
 * target_additional_data, the partial request flags and the temporary lists of a call do not outlive it, whether it
 * succeeded, was cancelled by a listener or threw. A later plain save() (background sync) dispatches what the
 * stored document holds, never the data of an earlier call.
 */

/**
 * @return array<string, mixed>
 */
function wrtRev10Payload(string $target, string $name): array
{
    return ['name' => $name, 'main' => '[]', 'targets' => json_encode([['ref_id' => $target, 'name' => 'T']])];
}

function wrtRev10CopyName(ObjectId $target): ?string
{
    $document = DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => $target], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return $document['sources'][0]['name'] ?? null;
}

/**
 * The per-call state of $source, through its public accessors.
 *
 * @return array<string, mixed>
 */
function wrtRev10State(WrtSource $source): array
{
    $tempEM = new ReflectionProperty(WrtSource::class, 'tempEM');

    return [
        'request' => $source->getRequest(),
        'target_additional_data' => $source->getTargetAdditionalData(),
        'options' => $source->getOptions(),
        'partial_generated_request' => $source->getPartialGeneratedRequest(),
        'has_partial_request' => (bool) $source->getHasPartialRequest(),
        'tempEM' => $tempEM->getValue($source),
    ];
}

const WRT_REV10_EMPTY_STATE = [
    'request' => null,
    'target_additional_data' => [],
    'options' => [],
    'partial_generated_request' => null,
    'has_partial_request' => false,
    'tempEM' => null,
];

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    $this->target = new ObjectId;
    DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $this->target, 'name' => 'T', 'sources' => []]);
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
});

afterEach(function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    WrtSource::flushEventListeners();
});

it('does not dispatch the target data of a cancelled call on a later save', function (string $event) {
    $source = (new WrtSource)->storeWithSync(new Request, wrtRev10Payload((string) $this->target, 'S1'));
    $cancel = true;
    WrtSource::{$event}(function () use (&$cancel) {
        return $cancel ? false : null;
    });

    $source->updateWithSync(new Request, wrtRev10Payload((string) $this->target, 'S2'), [], [WrtMiniSource::class => ['name' => 'CANCELLED']]);
    expect(wrtRev10CopyName($this->target))->toBe('S1');

    $cancel = false;
    $source->name = 'S3';
    $source->save();

    expect(wrtRev10CopyName($this->target))->toBe('S3')
        ->and(wrtRev10State($source))->toBe(WRT_REV10_EMPTY_STATE);
})->with(['saving', 'updating']);

it('does not dispatch the target data of a call that threw on a later save', function () {
    $source = (new WrtSource)->storeWithSync(new Request, wrtRev10Payload((string) $this->target, 'S1'));

    expect(fn () => $source->updateWithSync(new Request, ['name' => 'S2', 'main' => '[]', 'targets' => '{not json'], [], [WrtMiniSource::class => ['name' => 'FAILED']]))
        ->toThrow(MongoAutoSyncException::class);

    $source->name = 'S3';
    $source->save();

    expect(wrtRev10CopyName($this->target))->toBe('S3')
        ->and(wrtRev10State($source))->toBe(WRT_REV10_EMPTY_STATE);
});

it('applies the target data to its own call only', function () {
    $source = (new WrtSource)->storeWithSync(new Request, wrtRev10Payload((string) $this->target, 'S1'), [], [WrtMiniSource::class => ['name' => 'OVERRIDE']]);
    expect(wrtRev10CopyName($this->target))->toBe('OVERRIDE');

    // the instance the call ran on, saved again later
    $source = WrtSource::find($source->id);
    $source->updateWithSync(new Request, ['name' => 'S2'], ['request_type' => 'partial'], [WrtMiniSource::class => ['name' => 'OVERRIDE 2']]);
    expect(wrtRev10CopyName($this->target))->toBe('OVERRIDE 2')
        ->and(wrtRev10State($source))->toBe(WRT_REV10_EMPTY_STATE);

    $source->name = 'S3';
    $source->save();

    expect(wrtRev10CopyName($this->target))->toBe('S3');
});

it('keeps a context set before the call', function () {
    $source = (new WrtSource)->storeWithSync(new Request, wrtRev10Payload((string) $this->target, 'S1'));
    $source = WrtSource::find($source->id);
    $request = new Request(['name' => 'before']);
    $source->initDataForSync($request, [], ['request_type' => 'partial'], ['x' => 1]);

    $source->updateWithSync(new Request, ['name' => 'S2'], ['request_type' => 'partial']);

    expect($source->getRequest())->toBe($request)
        ->and($source->getTargetAdditionalData())->toBe(['x' => 1])
        ->and($source->getOptions())->toBe(['request_type' => 'partial'])
        ->and((bool) $source->getHasPartialRequest())->toBeTrue();
});
