<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MongoDB\BSON\ObjectId;
use MongoDB\Collection;
use MongoDB\Driver\Exception\ServerException;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeEventSynced;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamOpener;
use OfflineAgency\MongoAutoSync\Console\WatchChangeStreams;
use Tests\ChangeStreamFixtures\CsOther;
use Tests\ChangeStreamFixtures\CsPlain;
use Tests\ChangeStreamFixtures\CsSource;
use Tests\ChangeStreamFixtures\CsSourceTwin;
use Tests\ChangeStreamFixtures\CsTarget;
use Tests\ChangeStreamFixtures\FakeChangeStream;
use Tests\ChangeStreamFixtures\FakeOpener;
use Tests\Context\TestTenantResolver;

/*
 * F22 (experimental): mongo-sync:watch turns writes made outside the package (raw driver writes) into target sync
 * through a change stream. The "replica set" tests use a real stream (skipped on a standalone server); the "fake
 * stream" tests feed the adapter events of the shape the server sends, so its logic runs on any topology.
 */

const CS_TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

function csIsReplicaSet(): bool
{
    $hello = (array) DB::connection('mongodb')->getDatabase()->command(['hello' => 1])->toArray()[0];

    return isset($hello['setName']) || ($hello['msg'] ?? null) === 'isdbgrid';
}

function csNeedsReplicaSet(): void
{
    if (! csIsReplicaSet()) {
        test()->markTestSkipped('Change streams need a replica set.');
    }
}

/**
 * @param  array<string, mixed>  $options
 * @return array{int, string}
 */
function csWatch(array $options = []): array
{
    $exit = Artisan::call('mongo-sync:watch', $options + ['--model' => [CsSource::class]]);

    return [$exit, Artisan::output()];
}

function csCollection(string $name): Collection
{
    return DB::connection('mongodb')->getCollection($name);
}

/**
 * @return array<string, mixed>|null
 */
function csDoc(string $collection, mixed $id): ?array
{
    $doc = csCollection($collection)->findOne(['_id' => $id instanceof ObjectId ? $id : new ObjectId($id)], CS_TYPEMAP);

    return $doc === null ? null : (array) $doc;
}

function csInsertTarget(string $name = 'T'): ObjectId
{
    $id = new ObjectId;
    csCollection('cs_targets')->insertOne(['_id' => $id, 'name' => $name, 'sources' => [], 'main_source' => null]);

    return $id;
}

/**
 * A source written with the raw driver (no Eloquent, no package), referencing $targets.
 *
 * @param  list<ObjectId>  $targets
 */
function csRawSource(array $targets, string $name = 'Raw', ?ObjectId $main = null): ObjectId
{
    $id = new ObjectId;
    csCollection('cs_sources')->insertOne([
        '_id' => $id,
        'name' => $name,
        'targets' => array_map(fn (ObjectId $target) => ['ref_id' => (string) $target, 'name' => 'T'], $targets),
        'main' => $main === null ? null : ['ref_id' => (string) $main, 'name' => 'T'],
    ]);

    return $id;
}

/**
 * The copies of the sources on a target, without their timestamps.
 *
 * @return list<array<string, mixed>>
 */
function csCopies(ObjectId $target): array
{
    return array_map(fn (array $copy) => array_diff_key($copy, ['updated_at' => 1, 'created_at' => 1]), csDoc('cs_targets', $target)['sources'] ?? []);
}

function csEnablePreImages(string $collection): void
{
    DB::connection('mongodb')->getDatabase()->command(['collMod' => $collection, 'changeStreamPreAndPostImages' => ['enabled' => true]]);
}

/**
 * A change event as the server sends it with a typeMap of arrays.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function csEvent(string $operation, mixed $id, array $extra = [], string $collection = 'cs_sources'): array
{
    static $sequence = 0;
    $sequence++;

    return [
        '_id' => ['_data' => sprintf('fake%04d', $sequence)],
        'operationType' => $operation,
        'ns' => ['db' => DB::connection('mongodb')->getDatabaseName(), 'coll' => $collection],
        'documentKey' => ['_id' => $id],
    ] + $extra;
}

function csFake(array $events, mixed $idleToken = null): FakeOpener
{
    $opener = new FakeOpener(new FakeChangeStream($events, $idleToken));
    app()->instance(ChangeStreamOpener::class, $opener);

    return $opener;
}

/**
 * @return array<string, mixed>|null
 */
function csCheckpoint(string $name = 'default'): ?array
{
    $doc = csCollection('mongo_sync_stream_state')->findOne(['_id' => $name], CS_TYPEMAP);

    return $doc === null ? null : (array) $doc;
}

beforeEach(function () {
    foreach (['cs_sources', 'cs_targets', 'cs_plain', 'mongo_sync_stream_state'] as $collection) {
        csCollection($collection)->drop();
    }
    foreach (['cs_sources', 'cs_targets', 'cs_plain'] as $collection) {
        DB::connection('mongodb')->getDatabase()->createCollection($collection);
    }
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    config()->set('laravel-mongo-auto-sync.change_streams', ['models' => [], 'state_collection' => 'mongo_sync_stream_state']);
});

describe('replica set', function () {
    beforeEach(fn () => csNeedsReplicaSet());

    it('propagates a raw driver insert and update that bypass Eloquent', function () {
        $target = csInsertTarget();
        expect(csWatch(['--timeout' => 0])[0])->toBe(0);
        expect(csCheckpoint()['token'] ?? null)->not->toBeNull();

        $source = csRawSource([$target]);
        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('Resuming cs_sources on')->toContain("Synced the insert of cs_sources {$source}.")->toContain('Processed 1 change events (0 skipped')
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);

        csCollection('cs_sources')->updateOne(['_id' => $source], ['$set' => ['name' => 'Renamed']]);
        expect(csWatch(['--max-events' => 1, '--timeout' => 10])[0])->toBe(0)
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Renamed']]);
    });

    it('cleans the targets a replace or a delete leaves, from the pre-image', function () {
        csEnablePreImages('cs_sources');
        $first = csInsertTarget();
        $second = csInsertTarget();
        $main = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$first], 'Raw', $main);
        csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect(csDoc('cs_targets', $main)['main_source']['ref_id'])->toBe((string) $source);

        // replace: moves from $first to $second, drops the EmbedsOne
        csCollection('cs_sources')->replaceOne(['_id' => $source], ['name' => 'Replaced', 'targets' => [['ref_id' => (string) $second, 'name' => 'T']], 'main' => null]);
        expect(csWatch(['--max-events' => 1, '--timeout' => 10])[0])->toBe(0)
            ->and(csCopies($first))->toBe([])
            ->and(csCopies($second))->toBe([['ref_id' => (string) $source, 'name' => 'Replaced']])
            ->and(csDoc('cs_targets', $main)['main_source'])->toBeNull();

        csCollection('cs_sources')->deleteOne(['_id' => $source]);
        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(0)->and($output)->toContain("Synced the delete of cs_sources {$source}.")
            ->and(csCopies($second))->toBe([]);
    });

    it('stops with a resync request for a move or a delete without pre-images, without moving the checkpoint', function () {
        $first = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$first]);
        csWatch(['--max-events' => 1, '--timeout' => 10]);
        $checkpoint = csCheckpoint()['token'];

        csCollection('cs_sources')->updateOne(['_id' => $source], ['$set' => ['targets' => []]]);
        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(WatchChangeStreams::RESYNC_REQUIRED)
            ->and($output)->toContain("The update of cs_sources {$source} may have removed references, but the event has no pre-image: enable changeStreamPreAndPostImages")
            ->toContain('mongo-sync:analyse --fix')
            ->and(csCheckpoint()['token'])->toBe($checkpoint)
            ->and(csCopies($first))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);

        // it stays stopped until it is reset
        expect(csWatch(['--max-events' => 1, '--timeout' => 10])[0])->toBe(WatchChangeStreams::RESYNC_REQUIRED);
        expect(csWatch(['--reset' => true, '--timeout' => 0])[0])->toBe(0);
        csCollection('cs_sources')->deleteOne(['_id' => $source]);
        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(2)->and($output)->toContain("The delete of cs_sources {$source} may have removed references");
    });

    it('resumes from the checkpoint after a restart', function () {
        $first = csInsertTarget();
        $second = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $a = csRawSource([$first], 'A');
        $b = csRawSource([$second], 'B');

        expect(csWatch(['--max-events' => 1, '--timeout' => 10])[0])->toBe(0)
            ->and(csCopies($first))->toBe([['ref_id' => (string) $a, 'name' => 'A']])
            ->and(csCopies($second))->toBe([]);

        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(0)->and($output)->toContain("Synced the insert of cs_sources {$b}.")
            ->and(csCopies($second))->toBe([['ref_id' => (string) $b, 'name' => 'B']]);
    });

    it('replays an event whose checkpoint was not stored (crash), idempotently', function () {
        $target = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $before = csCheckpoint()['token'];
        $source = csRawSource([$target]);
        Event::listen(ChangeEventSynced::class, function () {
            throw new RuntimeException('crash after the sync, before the checkpoint');
        });

        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(1)->and($output)->toContain('crash after the sync, before the checkpoint')
            ->and(csCheckpoint()['token'])->toBe($before)
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);

        Event::forget(ChangeEventSynced::class);
        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(0)->and($output)->toContain("Synced the insert of cs_sources {$source}.")
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']])
            ->and(csCheckpoint()['token'])->not->toBe($before);
    });

    it('processes a duplicate delivery of the same event idempotently', function () {
        $target = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $before = csCheckpoint()['token'];
        $source = csRawSource([$target]);
        csWatch(['--max-events' => 1, '--timeout' => 10]);
        $after = csCheckpoint()['token'];
        $stored = csDoc('cs_targets', $target);

        // deliver it again
        csCollection('mongo_sync_stream_state')->updateOne(['_id' => 'default'], ['$set' => ['token' => $before]]);
        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(0)->and($output)->toContain("Synced the insert of cs_sources {$source}.")
            ->and(csCheckpoint()['token'])->toBe($after)
            ->and(array_diff_key(csDoc('cs_targets', $target), ['updated_at' => 1]))->toEqual(array_diff_key($stored, ['updated_at' => 1]))
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);
    });

    it('stops with a resync request when a watched collection is dropped', function () {
        csWatch(['--timeout' => 0]);
        csCollection('cs_sources')->drop();

        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(WatchChangeStreams::RESYNC_REQUIRED)
            ->and($output)->toContain("Stream 'default' was invalidated by a drop of")
            ->toContain('restart mongo-sync:watch with --reset');
    });

    it('stops with a resync request when the resume token is no longer in the oplog', function () {
        csWatch(['--timeout' => 0]);
        csRawSource([csInsertTarget()]);
        csWatch(['--max-events' => 1, '--timeout' => 10]);
        // the token of that event with another cluster time: an event the oplog does not hold (any more)
        $token = csCheckpoint()['token'];
        $token['_data'] = '82'.'00000001'.'00000001'.substr($token['_data'], 18);
        csCollection('mongo_sync_stream_state')->updateOne(['_id' => 'default'], ['$set' => ['token' => $token]]);

        [$exit, $output] = csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect($exit)->toBe(WatchChangeStreams::RESYNC_REQUIRED)
            ->and($output)->toContain("The resume token of stream 'default' is no longer in the oplog: events were lost.");
    });

    it('ignores the target writes of its own sync when the target collection is watched too', function () {
        $target = csInsertTarget();
        $options = ['--model' => [CsSource::class, CsTarget::class]];
        csWatch($options + ['--timeout' => 0]);
        $source = csRawSource([$target]);

        // the insert of the source, then the update the sync made on the target
        [$exit, $output] = csWatch($options + ['--max-events' => 2, '--timeout' => 10]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain("Skipped the update of cs_targets {$target}: only fields written by the sync changed.")
            ->toContain('Processed 2 change events (1 skipped')
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);

        // nothing else was written: no loop
        [$exit, $output] = csWatch($options + ['--timeout' => 1]);
        expect($output)->toContain('Processed 0 change events');
    });
});

it('fails fast on a standalone server', function () {
    if (csIsReplicaSet()) {
        $this->markTestSkipped('Needs a standalone server.');
    }

    [$exit, $output] = csWatch(['--timeout' => 0]);
    expect($exit)->toBe(1)->and($output)->toContain('mongo-sync:watch needs a replica set or a sharded cluster: change streams are not available on a standalone server.');
});

describe('fake stream', function () {
    it('syncs insert, update, replace and delete events and stores each token after its sync', function () {
        $first = csInsertTarget();
        $second = csInsertTarget();
        $source = csRawSource([$second], 'Now');
        $before = ['_id' => $source, 'name' => 'Old', 'targets' => [['ref_id' => (string) $first, 'name' => 'T']], 'main' => null];
        $tokens = [];
        Event::listen(ChangeEventSynced::class, function (ChangeEventSynced $synced) use (&$tokens) {
            expect($synced->model)->toBe(CsSource::class);
            $tokens[] = [$synced->event['_id'], csCheckpoint()['token'] ?? null];
        });
        $events = [
            csEvent('insert', $source),
            csEvent('update', $source, ['updateDescription' => ['updatedFields' => ['name' => 'Now'], 'removedFields' => [], 'truncatedArrays' => []]]),
            csEvent('update', $source, ['updateDescription' => ['updatedFields' => ['targets.0' => []], 'removedFields' => [], 'truncatedArrays' => []], 'fullDocumentBeforeChange' => $before]),
            csEvent('replace', $source, ['fullDocumentBeforeChange' => $before]),
        ];
        $opener = csFake($events, ['_data' => 'idle']);

        [$exit, $output] = csWatch(['--max-events' => 4]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('Watching cs_sources on')->toContain('from now')->toContain('Processed 4 change events (0 skipped')
            ->and(csCopies($first))->toBe([])
            ->and(csCopies($second))->toBe([['ref_id' => (string) $source, 'name' => 'Now']])
            ->and(csCheckpoint()['token'])->toBe($events[3]['_id'])
            ->and(csCheckpoint()['collections'])->toBe(['cs_sources']);
        // the token of an event is stored only after its sync: the listener still sees the previous one
        expect($tokens[1])->toBe([$events[1]['_id'], $events[0]['_id']]);
        expect($opener->options)->toMatchArray(['fullDocumentBeforeChange' => 'whenAvailable'])->not->toHaveKey('resumeAfter');
    });

    it('opens the stream after the stored token, on the allowlisted collections only', function () {
        csCollection('mongo_sync_stream_state')->insertOne(['_id' => 'default', 'token' => ['_data' => 'stored']]);
        $opener = csFake([], ['_data' => 'stored']);

        [$exit, $output] = csWatch(['--timeout' => 0]);
        expect($exit)->toBe(0)->and($output)->toContain('Resuming cs_sources')
            ->and($opener->options['resumeAfter'])->toBe(['_data' => 'stored'])
            ->and($opener->pipeline[0]['$match']['$or'][0])->toBe(['ns.coll' => ['$in' => ['cs_sources']]]);

        // --reset forgets it; the idle post-batch token becomes the checkpoint
        csFake([], ['_data' => 'idle']);
        csWatch(['--timeout' => 0, '--reset' => true]);
        expect(csCheckpoint()['token'])->toBe(['_data' => 'idle']);
    });

    it('deletes the copies of a deleted source from the pre-image', function () {
        $target = csInsertTarget();
        $source = csRawSource([$target]);
        csWatch(['--timeout' => 0]);
        csFake([csEvent('insert', $source)]);
        csWatch(['--max-events' => 1]);
        csCollection('cs_sources')->deleteOne(['_id' => $source]);

        csFake([csEvent('delete', $source, ['fullDocumentBeforeChange' => ['_id' => $source, 'targets' => [['ref_id' => (string) $target]]]])]);
        expect(csWatch(['--max-events' => 1])[0])->toBe(0)
            ->and(csCopies($target))->toBe([]);
    });

    it('requires a pre-image only when references may have been removed', function (string $operation, array $extra, int $exit) {
        $target = csInsertTarget();
        $source = csRawSource([$target]);
        csFake([csEvent($operation, $source, $extra)]);

        [$code, $output] = csWatch(['--max-events' => 1]);
        expect($code)->toBe($exit, $output);
    })->with([
        'insert' => ['insert', [], 0],
        'update of an item' => ['update', ['updateDescription' => ['updatedFields' => ['name' => 'x'], 'removedFields' => []]], 0],
        'update of a reference' => ['update', ['updateDescription' => ['updatedFields' => [], 'removedFields' => ['main']]], 2],
        'truncated references' => ['update', ['updateDescription' => ['updatedFields' => [], 'removedFields' => [], 'truncatedArrays' => [['field' => 'targets', 'newSize' => 0]]]], 2],
        'replace' => ['replace', [], 2],
        'delete' => ['delete', [], 2],
        'expired pre-image' => ['delete', ['fullDocumentBeforeChange' => null], 2],
    ]);

    it('needs no pre-image for a model without relationships, and skips updates of sync fields only', function () {
        $id = new ObjectId;
        csCollection('cs_plain')->insertOne(['_id' => $id, 'name' => 'P']);
        csFake([
            csEvent('delete', $id, [], 'cs_plain'),
            csEvent('insert', 7, [], 'cs_plain'),
            csEvent('update', 'abc', ['updateDescription' => ['updatedFields' => ['name' => 'Q']]], 'cs_plain'),
            csEvent('update', $id, ['updateDescription' => ['updatedFields' => ['updated_at' => 1, 'sources.0.name' => 'x']]], 'cs_targets'),
        ]);

        [$exit, $output] = csWatch(['--model' => [CsPlain::class, CsTarget::class, CsSource::class], '--max-events' => 4]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain("Synced the delete of cs_plain {$id}.")
            ->toContain('Synced the insert of cs_plain 7.')
            ->toContain('Synced the update of cs_plain abc.')
            ->toContain("Skipped the update of cs_targets {$id}")
            ->toContain('Processed 4 change events (1 skipped');
    });

    it('stops with a resync request on invalidate and dropDatabase', function (string $operation) {
        csFake([['_id' => ['_data' => 'x'], 'operationType' => $operation, 'ns' => ['db' => 'any']]]);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        expect($exit)->toBe(2)->and($output)->toContain("Stream 'default' was invalidated by a {$operation} of {\"db\":\"any\"}");
    })->with(['invalidate', 'dropDatabase', 'rename']);

    it('maps server errors of the stream', function (int $code, int $exit, string $message) {
        app()->instance(ChangeStreamOpener::class, new FakeOpener(new ServerException('server says no', $code)));

        [$status, $output] = csWatch(['--timeout' => 0]);
        expect($status)->toBe($exit)->and($output)->toContain($message);
    })->with([
        'standalone' => [40573, 1, 'needs a replica set or a sharded cluster'],
        'token not found' => [280, 2, 'is no longer in the oplog'],
        'history lost' => [286, 2, 'is no longer in the oplog'],
        'other' => [13, 1, 'server says no'],
    ]);

    it('stops at the timeout while idle and stores the idle token once', function () {
        csFake([], ['_data' => 'idle']);

        expect(csWatch(['--timeout' => 0.05])[0])->toBe(0)
            ->and(csCheckpoint()['token'])->toBe(['_data' => 'idle']);
    });

    it('reads the allowlist from the configuration', function () {
        config()->set('laravel-mongo-auto-sync.change_streams.models', [CsPlain::class]);
        $opener = csFake([]);

        expect(Artisan::call('mongo-sync:watch', ['--timeout' => 0]))->toBe(0)
            ->and($opener->pipeline[0]['$match']['$or'][0])->toBe(['ns.coll' => ['$in' => ['cs_plain']]]);
    });
});

it('rejects an invalid configuration before opening a stream', function (array $options, string $message, ?Closure $setup = null) {
    $setup?->__invoke();
    app()->instance(ChangeStreamOpener::class, new FakeOpener(new LogicException('must not be opened')));

    $exit = Artisan::call('mongo-sync:watch', $options);
    expect($exit)->toBe(1)->and(Artisan::output())->toContain($message);
})->with([
    'no model' => [[], 'No source model to watch'],
    'not a model' => [['--model' => [stdClass::class]], 'stdClass is not a model extending MDModel'],
    'two connections' => [['--model' => [CsSource::class, CsOther::class]], "is not on the MongoDB connection 'mongodb'"],
    'shared collection' => [['--model' => [CsSource::class, CsSourceTwin::class]], 'share the collection cs_sources'],
    'state collection' => [['--model' => [CsSource::class]], 'The state collection cs_sources cannot be watched', fn () => config()->set('laravel-mongo-auto-sync.change_streams.state_collection', 'cs_sources')],
    'tenant contexts' => [['--model' => [CsSource::class]], 'does not support a context_resolver', fn () => config()->set('laravel-mongo-auto-sync.context_resolver', TestTenantResolver::class)],
    'max-events' => [['--model' => [CsSource::class], '--max-events' => '0'], '--max-events must be a positive integer'],
    'max-events text' => [['--model' => [CsSource::class], '--max-events' => 'x'], '--max-events must be a positive integer'],
    'timeout' => [['--model' => [CsSource::class], '--timeout' => '-1'], '--timeout a number of seconds'],
    'timeout text' => [['--model' => [CsSource::class], '--timeout' => 'soon'], '--timeout a number of seconds'],
]);
