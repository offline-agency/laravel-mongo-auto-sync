<?php

use Illuminate\Console\Signals;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Timestamp;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\ConnectionTimeoutException;
use MongoDB\Driver\Exception\ServerException;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeEventFailed;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeEventSynced;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamOpener;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamReconnecting;
use OfflineAgency\MongoAutoSync\Console\WatchChangeStreams;
use Tests\ChangeStreamFixtures\CsOther;
use Tests\ChangeStreamFixtures\CsParent;
use Tests\ChangeStreamFixtures\CsPlain;
use Tests\ChangeStreamFixtures\CsSource;
use Tests\ChangeStreamFixtures\CsSourceTwin;
use Tests\ChangeStreamFixtures\CsTarget;
use Tests\ChangeStreamFixtures\FakeChangeStream;
use Tests\ChangeStreamFixtures\FakeOpener;
use Tests\Context\TestTenantResolver;

/*
 * F22: mongo-sync:watch turns writes made outside the package (raw driver writes) into target sync through a change
 * stream. The "replica set" tests use a real stream (skipped on a standalone server); the "fake stream" tests feed
 * the adapter events of the shape the stream pipeline sends, so its logic runs on any topology.
 *
 * Every external write of a source comes back on a real stream with a second event: the revision the adapter gives
 * the source (skipped). A run that must process a write and its revision uses --max-events=2.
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

function csEnablePreImages(string $collection, bool $enabled = true): void
{
    DB::connection('mongodb')->getDatabase()->command(['collMod' => $collection, 'changeStreamPreAndPostImages' => ['enabled' => $enabled]]);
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
    foreach (['cs_sources', 'cs_targets', 'cs_plain', 'cs_parents', 'mongo_sync_stream_state', 'mongo_sync_stream_failures'] as $collection) {
        csCollection($collection)->drop();
    }
    foreach (['cs_sources', 'cs_targets', 'cs_plain'] as $collection) {
        DB::connection('mongodb')->getDatabase()->createCollection($collection);
    }
    // the sources with relationships (CsTarget is the source of 'owner')
    csEnablePreImages('cs_sources');
    csEnablePreImages('cs_targets');
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    config()->set('laravel-mongo-auto-sync.change_streams', ['models' => [], 'state_collection' => 'mongo_sync_stream_state']);
    Sleep::fake();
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
        // the revision given to the insert (skipped), then the update
        [$exit, $output] = csWatch(['--max-events' => 2, '--timeout' => 10]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain("Skipped the update of cs_sources {$source}: only fields written by the sync changed.")
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Renamed']])
            ->and(csDoc('cs_sources', $source)['_sync_revision'])->toBe(2);
    });

    it('cleans the targets a replace or a delete leaves, from the pre-image', function () {
        $first = csInsertTarget();
        $second = csInsertTarget();
        $main = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$first], 'Raw', $main);
        csWatch(['--max-events' => 1, '--timeout' => 10]);
        expect(csDoc('cs_targets', $main)['main_source']['ref_id'])->toBe((string) $source);

        // replace: moves from $first to $second, drops the EmbedsOne
        csCollection('cs_sources')->replaceOne(['_id' => $source], ['name' => 'Replaced', 'targets' => [['ref_id' => (string) $second, 'name' => 'T']], 'main' => null]);
        expect(csWatch(['--max-events' => 2, '--timeout' => 10])[0])->toBe(0)
            ->and(csCopies($first))->toBe([])
            ->and(csCopies($second))->toBe([['ref_id' => (string) $source, 'name' => 'Replaced']])
            ->and(csDoc('cs_targets', $main)['main_source'])->toBeNull();

        csCollection('cs_sources')->deleteOne(['_id' => $source]);
        [$exit, $output] = csWatch(['--max-events' => 2, '--timeout' => 10]);
        expect($exit)->toBe(0)->and($output)->toContain("Synced the delete of cs_sources {$source}.")
            ->and(csCopies($second))->toBe([]);
    });

    it('stops with a resync request for a move or a delete without pre-images, without moving the checkpoint', function () {
        csEnablePreImages('cs_sources', false);
        config()->set('laravel-mongo-auto-sync.change_streams.check_pre_images', false);
        $first = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$first]);
        csWatch(['--max-events' => 2, '--timeout' => 10]);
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
            // the same copy (the replayed event gave the source a newer revision: only the stamp moved)
            ->and(array_diff_key(csDoc('cs_targets', $target), ['updated_at' => 1, '_sync_refs' => 1]))->toEqual(array_diff_key($stored, ['updated_at' => 1, '_sync_refs' => 1]))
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

        // the insert of the source, the revision given to it, then the update the sync made on the target
        [$exit, $output] = csWatch($options + ['--max-events' => 3, '--timeout' => 10]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain("Skipped the update of cs_targets {$target}: only fields written by the sync changed.")
            ->toContain('Processed 3 change events (2 skipped')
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
    'state collection' => [['--model' => [CsSource::class]], 'The collection cs_sources of mongo-sync:watch cannot be watched', fn () => config()->set('laravel-mongo-auto-sync.change_streams.state_collection', 'cs_sources')],
    'failed collection' => [['--model' => [CsSource::class]], 'The collection cs_sources of mongo-sync:watch cannot be watched', fn () => config()->set('laravel-mongo-auto-sync.change_streams.failed_collection', 'cs_sources')],
    'on_failure' => [['--model' => [CsSource::class]], "change_streams.on_failure must be 'stop' or 'dead_letter'", fn () => config()->set('laravel-mongo-auto-sync.change_streams.on_failure', 'ignore')],
    'event_attempts' => [['--model' => [CsSource::class]], 'change_streams.event_attempts must be an integer of at least 1.', fn () => config()->set('laravel-mongo-auto-sync.change_streams.event_attempts', 0)],
    'lease_seconds' => [['--model' => [CsSource::class]], 'change_streams.lease_seconds must be an integer of at least 3.', fn () => config()->set('laravel-mongo-auto-sync.change_streams.lease_seconds', '30')],
    'reconnect_attempts' => [['--model' => [CsSource::class]], 'change_streams.reconnect_attempts must be an integer of at least 0 or null.', fn () => config()->set('laravel-mongo-auto-sync.change_streams.reconnect_attempts', -1)],
    'memory' => [['--model' => [CsSource::class], '--memory' => '0'], '--max-events and --memory must be positive integers'],
    'tenant contexts' => [['--model' => [CsSource::class]], 'does not support a context_resolver', fn () => config()->set('laravel-mongo-auto-sync.context_resolver', TestTenantResolver::class)],
    'max-events' => [['--model' => [CsSource::class], '--max-events' => '0'], '--max-events and --memory must be positive integers'],
    'max-events text' => [['--model' => [CsSource::class], '--max-events' => 'x'], '--max-events and --memory must be positive integers'],
    'timeout' => [['--model' => [CsSource::class], '--timeout' => '-1'], '--timeout a number of seconds'],
    'timeout text' => [['--model' => [CsSource::class], '--timeout' => 'soon'], '--timeout a number of seconds'],
]);

describe('external writes on a replica set', function () {
    beforeEach(fn () => csNeedsReplicaSet());

    it('gives an external replace the next revision, so its copy replaces the copy of the earlier state', function () {
        $target = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$target], 'Raw');
        csWatch(['--max-events' => 2, '--timeout' => 10]);
        expect(csDoc('cs_sources', $source)['_sync_revision'])->toBe(1);

        // a replacement without the bookkeeping fields: the copy on the same target must still move
        csCollection('cs_sources')->replaceOne(['_id' => $source], ['name' => 'Replaced', 'targets' => [['ref_id' => (string) $target, 'name' => 'T']], 'main' => null]);
        [$exit, $output] = csWatch(['--max-events' => 2, '--timeout' => 10]);
        expect($exit)->toBe(0, $output)
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Replaced']])
            ->and(csDoc('cs_sources', $source)['_sync_revision'])->toBe(2)
            ->and(csDoc('cs_sources', $source)['_sync_epoch'])->toBeString();
    });

    it('adds back a reference an external write removed then restored', function () {
        $target = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$target]);
        csWatch(['--max-events' => 2, '--timeout' => 10]);

        csCollection('cs_sources')->updateOne(['_id' => $source], ['$set' => ['targets' => []]]);
        csWatch(['--max-events' => 2, '--timeout' => 10]);
        expect(csCopies($target))->toBe([]);

        csCollection('cs_sources')->updateOne(['_id' => $source], ['$set' => ['targets' => [['ref_id' => (string) $target, 'name' => 'T']]]]);
        [$exit, $output] = csWatch(['--max-events' => 2, '--timeout' => 10]);
        expect($exit)->toBe(0, $output)
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);
    });
});

describe('operations', function () {
    it('syncs the writes made through the model without giving them another revision', function () {
        $target = csInsertTarget();
        $source = new ObjectId;
        csCollection('cs_sources')->insertOne(['_id' => $source, 'name' => 'M', 'targets' => [['ref_id' => (string) $target, 'name' => 'T']], 'main' => null, '_sync_revision' => 5, '_sync_epoch' => 'e1']);
        $before = ['_id' => $source, '_sync_revision' => 4, 'targets' => [['ref_id' => (string) $target]]];
        csFake([
            csEvent('insert', $source, ['fullDocument' => ['_sync_revision' => 5]]),
            csEvent('update', $source, ['updateDescription' => ['updatedFields' => ['name' => true, '_sync_revision' => true]]]),
            csEvent('replace', $source, ['fullDocument' => ['_sync_revision' => 5], 'fullDocumentBeforeChange' => $before]),
        ]);

        [$exit, $output] = csWatch(['--max-events' => 3]);
        expect($exit)->toBe(0, $output)
            ->and(csDoc('cs_sources', $source)['_sync_revision'])->toBe(5)
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'M']]);
    });

    it('leaves a source deleted before its event to the delete event', function () {
        $missing = new ObjectId;
        csFake([csEvent('insert', $missing)]);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        expect($exit)->toBe(0, $output)->and($output)->toContain("Synced the insert of cs_sources {$missing}.")
            ->and(csDoc('cs_sources', $missing))->toBeNull();
    });

    it('projects the events to the fields the sync reads', function () {
        $opener = csFake([]);
        csWatch(['--timeout' => 0]);

        $project = $opener->pipeline[1]['$project'];
        expect($project)->toHaveKeys(['documentKey', 'updateDescription.updatedFields', 'fullDocument._sync_revision', 'fullDocumentBeforeChange._sync_epoch', 'fullDocumentBeforeChange.targets.ref_id', 'fullDocumentBeforeChange.main.ref_id'])
            ->not->toHaveKey('fullDocument')
            ->and($opener->options['maxAwaitTimeMS'])->toBe(1000);
    });

    it('reads the changed field names of a real event through the projection', function () {
        csNeedsReplicaSet();
        $target = csInsertTarget();
        csWatch(['--timeout' => 0]);
        $source = csRawSource([$target]);
        csWatch(['--max-events' => 2, '--timeout' => 10]);
        Event::listen(ChangeEventSynced::class, function (ChangeEventSynced $synced) {
            expect($synced->event['updateDescription']['updatedFields'])->toBe(['name' => true]);
        });

        csCollection('cs_sources')->updateOne(['_id' => $source], ['$set' => ['name' => str_repeat('x', 1000)]]);
        expect(csWatch(['--max-events' => 1, '--timeout' => 10])[0])->toBe(0);
    });

    it('refuses to start without pre-images on a watched source with relationships', function () {
        csEnablePreImages('cs_sources', false);
        $opener = csFake([]);

        [$exit, $output] = csWatch(['--timeout' => 0]);
        expect($exit)->toBe(1)->and($output)->toContain('Pre-images are not enabled on cs_sources')->toContain('collMod: "cs_sources"')
            ->and($opener->opened)->toBe(0);

        config()->set('laravel-mongo-auto-sync.change_streams.check_pre_images', false);
        expect(csWatch(['--timeout' => 0])[0])->toBe(0);
    });

    it('reports a watched collection that does not exist yet and the relationships it does not sync', function () {
        csCollection('cs_targets')->drop();
        csFake([]);

        [$exit, $output] = csWatch(['--model' => [CsSource::class, CsTarget::class, CsParent::class], '--timeout' => 0]);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('The collection cs_targets does not exist yet')
            ->toContain(CsParent::class.': children not synced by mongo-sync:watch');
    });

    it('refuses a stream another process runs, or stands by for it with --wait', function () {
        csCollection('mongo_sync_stream_state')->insertOne(['_id' => 'default', 'owner' => 'other-host:1:ab', 'lease_until' => new UTCDateTime((time() + 600) * 1000)]);
        $opener = csFake([]);

        [$exit, $output] = csWatch(['--timeout' => 0]);
        expect($exit)->toBe(1)->and($output)->toContain("Stream 'default' is run by other-host:1:ab: start this process with --wait");

        [$exit, $output] = csWatch(['--timeout' => 0, '--wait' => true]);
        expect($exit)->toBe(0, $output)->and($output)->toContain("Standing by: stream 'default' is run by other-host:1:ab.")->toContain('Stopped: timeout')
            ->and($opener->opened)->toBe(0)
            ->and(csCheckpoint()['owner'])->toBe('other-host:1:ab');
    });

    it('takes over an expired lease and gives it up when it stops', function () {
        csCollection('mongo_sync_stream_state')->insertOne(['_id' => 'default', 'owner' => 'crashed:1:ab', 'lease_until' => new UTCDateTime((time() - 5) * 1000), 'token' => ['_data' => 'kept']]);
        $opener = csFake([], ['_data' => 'kept']);

        [$exit, $output] = csWatch(['--timeout' => 0]);
        expect($exit)->toBe(0, $output)->and($output)->toContain('Resuming cs_sources')
            ->and($opener->options['resumeAfter'])->toBe(['_data' => 'kept'])
            ->and(csCheckpoint()['owner'])->toBeNull();
    });

    it('stops without moving the checkpoint when another process took the lease over', function () {
        $target = csInsertTarget();
        $source = csRawSource([$target]);
        Event::listen(ChangeEventSynced::class, function () {
            csCollection('mongo_sync_stream_state')->updateOne(['_id' => 'default'], ['$set' => ['owner' => 'successor:1:ab']]);
        });
        csFake([csEvent('insert', $source)]);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        expect($exit)->toBe(1)->and($output)->toContain("Stream 'default' is now run by another process")
            ->and(csCheckpoint())->not->toHaveKey('token')
            ->and(csCheckpoint()['owner'])->toBe('successor:1:ab');
    });

    it('reopens the stream from the last checkpoint after a transient error', function (Throwable $error) {
        $target = csInsertTarget();
        $source = csRawSource([$target]);
        $reconnects = [];
        Event::listen(ChangeStreamReconnecting::class, function (ChangeStreamReconnecting $reconnecting) use (&$reconnects) {
            $reconnects[] = [$reconnecting->stream, $reconnecting->attempt, $reconnecting->exception->getMessage()];
        });
        $opener = new FakeOpener([$error, new FakeChangeStream([csEvent('insert', $source)])]);
        app()->instance(ChangeStreamOpener::class, $opener);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        expect($exit)->toBe(0, $output)->and($output)->toContain("Stream 'default' interrupted (down): reopening it from the last checkpoint in")
            ->and($opener->opened)->toBe(2)
            ->and($reconnects)->toBe([['default', 1, 'down']])
            ->and(csCopies($target))->toBe([['ref_id' => (string) $source, 'name' => 'Raw']]);
    })->with([
        'network' => [new ConnectionTimeoutException('down')],
        'failover' => [new ServerException('down', 10107)],
    ]);

    it('exits after reconnect_attempts transient errors in a row, or at a stop condition while it waits', function () {
        config()->set('laravel-mongo-auto-sync.change_streams.reconnect_attempts', 1);
        app()->instance(ChangeStreamOpener::class, new FakeOpener(new ConnectionTimeoutException('still down')));

        [$exit, $output] = csWatch(['--timeout' => 10]);
        expect($exit)->toBe(1)->and($output)->toContain("Stream 'default' failed 2 times in a row: still down");

        config()->set('laravel-mongo-auto-sync.change_streams.reconnect_attempts', null);
        [$exit, $output] = csWatch(['--timeout' => 0]);
        expect($exit)->toBe(0, $output)->and($output)->toContain('Stopped: timeout');
    });

    it('replays an event whose sync hit a transient error', function () {
        $target = csInsertTarget();
        $source = csRawSource([$target]);
        $calls = 0;
        Event::listen(ChangeEventSynced::class, function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionTimeoutException('lost the primary');
            }
        });
        $opener = csFake([csEvent('insert', $source)]);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        expect($exit)->toBe(0, $output)->and($output)->toContain('interrupted (lost the primary)')
            ->and($calls)->toBe(2)
            ->and($opener->opened)->toBe(2);
    });

    it('retries a failed sync, then stops at the event', function () {
        config()->set('laravel-mongo-auto-sync.change_streams.event_attempts', 2);
        $source = csRawSource([csInsertTarget()]);
        $failed = [];
        Event::listen(ChangeEventSynced::class, fn () => throw new RuntimeException('target rejected the copy'));
        Event::listen(ChangeEventFailed::class, function (ChangeEventFailed $event) use (&$failed) {
            $failed[] = [$event->stream, $event->model, $event->attempts, $event->deadLettered, $event->exception->getMessage(), $event->event['operationType']];
        });
        csFake([csEvent('insert', $source)]);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        expect($exit)->toBe(1)
            ->and($output)->toContain("The sync of the insert of cs_sources {$source} failed (target rejected the copy): attempt 1 of 2, retrying in")
            ->toContain("failed after 2 attempt(s): the stream stops at this event (on_failure 'stop')")
            ->and($failed)->toBe([['default', CsSource::class, 2, false, 'target rejected the copy', 'insert']])
            ->and(csCheckpoint())->not->toHaveKey('token');
    });

    it('stores an event that keeps failing and goes on, with on_failure dead_letter', function () {
        config()->set('laravel-mongo-auto-sync.change_streams.on_failure', 'dead_letter');
        config()->set('laravel-mongo-auto-sync.change_streams.event_attempts', 1);
        $source = csRawSource([csInsertTarget()]);
        Event::listen(ChangeEventSynced::class, fn () => throw new RuntimeException('poison'));
        $events = [csEvent('insert', $source)];
        csFake($events);

        [$exit, $output] = csWatch(['--max-events' => 1]);
        $stored = csCollection('mongo_sync_stream_failures')->findOne([], CS_TYPEMAP);
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('stored in mongo_sync_stream_failures, the stream goes on')->toContain('1 failed: dead-lettered')
            ->and(csCheckpoint()['token'])->toBe($events[0]['_id'])
            ->and($stored)->toMatchArray(['stream' => 'default', 'token' => $events[0]['_id'], 'operation' => 'insert', 'collection' => 'cs_sources', 'error' => 'RuntimeException: poison', 'attempts' => 1])
            ->and((string) $stored['document_key'])->toBe((string) $source);
    });

    it('stops cleanly on a signal and when the memory limit is reached', function () {
        if (! function_exists('posix_kill') || ! extension_loaded('pcntl')) {
            $this->markTestSkipped('Needs pcntl and posix.');
        }
        // Laravel turns signal traps off in unit tests
        Signals::resolveAvailabilityUsing(fn () => true);
        $source = csRawSource([csInsertTarget()]);
        Event::listen(ChangeEventSynced::class, fn () => posix_kill(getmypid(), SIGTERM));
        csFake([csEvent('insert', $source), csEvent('insert', $source)]);

        try {
            [$exit, $output] = csWatch([]);
        } finally {
            Signals::resolveAvailabilityUsing(fn () => false);
        }
        expect($exit)->toBe(0, $output)->and($output)->toContain('Processed 1 change events')->toContain('Stopped: signal')
            ->and(csCheckpoint()['owner'])->toBeNull();

        Event::forget(ChangeEventSynced::class);
        csFake([], ['_data' => 'idle']);
        [$exit, $output] = csWatch(['--memory' => 1]);
        expect($exit)->toBe(0)->and($output)->toContain('Stopped: memory');
    });

    it('renews its lease while idle', function () {
        config()->set('laravel-mongo-auto-sync.change_streams.lease_seconds', 3);
        csCollection('mongo_sync_stream_state')->insertOne(['_id' => 'default', 'token' => ['_data' => 'same']]);
        csFake([], ['_data' => 'same']);
        $started = microtime(true);

        expect(csWatch(['--timeout' => 1.3])[0])->toBe(0);
        expect(microtime(true) - $started)->toBeGreaterThan(1.2);
    });

    it('reports the state of the streams', function () {
        expect(csWatch(['--status' => true]))->toBe([0, "No stream has stored a checkpoint yet.\n"]);

        $source = csRawSource([csInsertTarget()]);
        $wallTime = new UTCDateTime((time() - 60) * 1000);
        csFake([csEvent('insert', $source, ['wallTime' => $wallTime])]);
        csWatch(['--max-events' => 1]);
        csCollection('mongo_sync_stream_state')->insertOne(['_id' => 'other', 'owner' => 'host:2:cd', 'lease_until' => new UTCDateTime((time() + 600) * 1000), 'collections' => ['cs_plain']]);
        csCollection('mongo_sync_stream_failures')->insertOne(['stream' => 'default']);

        [$exit, $output] = csWatch(['--status' => true]);
        expect($exit)->toBe(0)->and($output)->toContain('Stream')->toContain('default')->toContain('host:2:cd')->toContain('cs_plain');

        [, $json] = csWatch(['--status' => true, '--json' => true]);
        $rows = json_decode($json, true);
        expect($rows[0])->toMatchArray(['name' => 'default', 'collections' => 'cs_sources', 'owner' => null, 'lease_until' => null, 'failures' => 1])
            ->and($rows[0]['lag_seconds'])->toBeGreaterThanOrEqual(59.0)
            ->and($rows[0]['event_time'])->toBe($wallTime->toDateTime()->format(DATE_ATOM))
            ->and($rows[0]['checkpoint_at'])->toBeString()
            ->and($rows[1])->toMatchArray(['name' => 'other', 'owner' => 'host:2:cd', 'event_time' => null, 'checkpoint_at' => null, 'lag_seconds' => null, 'failures' => 0]);
    });

    it('stores the cluster time of an event without a wall time', function () {
        $source = csRawSource([csInsertTarget()]);
        csFake([csEvent('insert', $source, ['clusterTime' => new Timestamp(1, 1_700_000_000)])]);

        csWatch(['--max-events' => 1]);
        expect((string) csCheckpoint()['event_time'])->toBe('1700000000000');
    });

    it('logs warnings and errors on the configured channel', function () {
        config()->set('laravel-mongo-auto-sync.change_streams.log_channel', 'cs');
        $logger = Mockery::mock();
        // the error of the first run; info lines only once log_level is 'info'
        $logger->shouldReceive('log')->once()->with('error', Mockery::pattern('/server says no/'), ['stream' => 'default']);
        $logger->shouldReceive('log')->atLeast()->once()->with('info', Mockery::type('string'), ['stream' => 'default']);
        Log::shouldReceive('channel')->with('cs')->andReturn($logger);
        app()->instance(ChangeStreamOpener::class, new FakeOpener(new ServerException('server says no', 13)));
        expect(csWatch(['--timeout' => 0])[0])->toBe(1);

        config()->set('laravel-mongo-auto-sync.change_streams.log_level', 'info');
        csFake([]);
        expect(csWatch(['--timeout' => 0])[0])->toBe(0);
    });
});
