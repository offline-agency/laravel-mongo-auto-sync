<?php

require_once __DIR__.'/OutboxHelpers.php';

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\MongoAutoSync\Exceptions\DurableSyncException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use OfflineAgency\MongoAutoSync\Outbox\DurableSync;
use OfflineAgency\MongoAutoSync\Outbox\OutboxWorker;
use Tests\Models\SubItem;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * Durable background sync (F09): failures, retries, dead letters, retention, redaction, topology and the
 * worker command.
 */

beforeEach(function () {
    obxReset();
    obxEnable();
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A WrtSource stored through storeWithSync() with $targets (raw WrtTarget documents created here).
 *
 * @return array{WrtSource, list<string>}
 */
function obxStoreWrtSource(string $name, int $targets = 1): array
{
    $ids = [];
    foreach (range(1, $targets) as $i) {
        $id = new ObjectId;
        DB::connection('mongodb')->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => "T{$i}", 'sources' => []]);
        $ids[] = (string) $id;
    }
    $source = (new WrtSource)->storeWithSync(new Request, [
        'name' => $name,
        'main' => '[]',
        'targets' => json_encode(array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $ids)),
    ]);

    return [$source, $ids];
}

/**
 * The names of the source copies on a WrtTarget (raw document).
 *
 * @return list<string>
 */
function obxWrtCopies(string $targetId): array
{
    $target = DB::connection('mongodb')->getCollection('wrt_targets')->findOne(['_id' => new ObjectId($targetId)], OBX_TYPEMAP);

    return array_column($target['sources'] ?? [], 'name');
}

function obxSkipUnlessReplicaSet(): void
{
    if (! obxIsReplicaSet()) {
        test()->markTestSkipped('Transactions need a replica set.');
    }
}

test('a transient failure is retried after the backoff, with the failure recorded without the message', function () {
    [, $targets] = obxStoreWrtSource('secret-value-42');
    $failures = 1;
    WrtTarget::$scope = function () use (&$failures) {
        if ($failures-- > 0) {
            throw new RuntimeException('cannot write the copy of secret-value-42', 7);
        }
    };

    $worker = new OutboxWorker('mongodb');
    expect($worker->process(10, 60))->toBe(['done' => 0, 'retried' => 1, 'dead' => 0, 'stale' => 0]);

    $intent = obxIntents()[0];
    expect($intent)->toMatchArray(['status' => 'pending', 'attempts' => 1, 'lease_owner' => null, 'lease_expires_at' => null])
        ->and($intent['last_error'])->toEqual(['class' => RuntimeException::class, 'code' => 7, 'at' => new UTCDateTime(Carbon::now())])
        ->and($intent['next_attempt_at'])->toEqual(new UTCDateTime(Carbon::now()->addSeconds(10)))
        // no value of the application in the intent outside the stored job (ids only here)
        ->and(json_encode(array_diff_key($intent, ['job' => true])))->not->toContain('secret-value-42')
        ->and($intent['job'])->not->toContain('secret-value-42');

    // not due yet
    expect($worker->process(10, 60)['retried'] + $worker->process(10, 60)['done'])->toBe(0);

    Carbon::setTestNow(Carbon::now()->addSeconds(10));
    expect($worker->process(10, 60)['done'])->toBe(1)
        ->and(obxWrtCopies($targets[0]))->toBe(['secret-value-42'])
        ->and(obxIntents()[0])->toMatchArray(['status' => 'done', 'attempts' => 2])
        // the last failure stays as history
        ->and(obxIntents()[0]['last_error']['class'])->toBe(RuntimeException::class);
});

test('a poison intent becomes a dead letter after max_attempts with exponential backoff, and can be requeued', function () {
    config()->set('laravel-mongo-auto-sync.outbox.max_attempts', 3);
    config()->set('laravel-mongo-auto-sync.outbox.backoff_seconds', 5);
    config()->set('laravel-mongo-auto-sync.outbox.max_backoff_seconds', 8);
    [, $targets] = obxStoreWrtSource('poison');
    WrtTarget::$scope = fn () => throw new LogicException('always');
    $worker = new OutboxWorker('mongodb');

    $delays = [];
    foreach (range(1, 3) as $attempt) {
        $stats = $worker->process(10, 60);
        $intent = obxIntents()[0];
        $delays[] = $intent['next_attempt_at']->toDateTime()->getTimestamp() - Carbon::now()->getTimestamp();
        Carbon::setTestNow(Carbon::now()->addHour());
    }

    expect($stats)->toBe(['done' => 0, 'retried' => 0, 'dead' => 1, 'stale' => 0])
        ->and(array_slice($delays, 0, 2))->toBe([5, 8])
        ->and(obxIntents()[0])->toMatchArray(['status' => 'dead', 'attempts' => 3, 'expire_at' => null])
        ->and(obxIntents()[0]['last_error']['class'])->toBe(LogicException::class)
        ->and($worker->process(10, 60)['dead'])->toBe(0);

    WrtTarget::$scope = null;
    [$exitCode, $output] = obxCommand(['--requeue-dead' => true]);
    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Requeued 1 dead letters on mongodb.')
        ->and(obxIntents()[0])->toMatchArray(['status' => 'pending', 'attempts' => 0]);

    obxCommand(['--once' => true]);
    expect(obxWrtCopies($targets[0]))->toBe(['poison']);
});

test('an intent whose lease keeps expiring (a worker crashing on it) becomes a dead letter without another run', function () {
    config()->set('laravel-mongo-auto-sync.outbox.max_attempts', 1);
    $navigation = obxNavigation();
    obxStoreSubItem($navigation, 'crash loop');

    (new OutboxWorker('mongodb', null, 'crashing'))->claim(30);
    Carbon::setTestNow(Carbon::now()->addSeconds(30));
    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.SubItem::class, function () use (&$retrieved) {
        $retrieved++;
    });

    expect((new OutboxWorker('mongodb'))->process(10, 30))->toBe(['done' => 0, 'retried' => 0, 'dead' => 1, 'stale' => 0])
        ->and($retrieved)->toBe(0)
        ->and(obxIntents()[0])->toMatchArray(['status' => 'dead', 'attempts' => 2])
        ->and(obxIntents()[0]['last_error']['class'])->toBe(DurableSyncException::class);
});

test('a worker crash in the middle of a fan-out: the relation already written is not lost, the other is retried', function () {
    // removals then upserts of one job: the upsert fails after the removal was written
    [$source, $targets] = obxStoreWrtSource('first', 2);
    obxCommand(['--once' => true]);
    expect(obxWrtCopies($targets[0]))->toBe(['first']);

    $source->updateWithSync(new Request, ['name' => 'second', 'main' => '[]', 'targets' => json_encode([['ref_id' => $targets[1], 'name' => 'T']])]);
    $failed = false;
    WrtTarget::$scope = function () use (&$failed, $targets) {
        // the first target query after the removal from targets[0] was written: the upsert on targets[1]
        if (! $failed && obxWrtCopies($targets[0]) === []) {
            $failed = true;

            throw new RuntimeException('worker died');
        }
    };
    expect((new OutboxWorker('mongodb'))->process(10, 60)['retried'])->toBe(1)
        ->and(obxWrtCopies($targets[0]))->toBe([])
        ->and(obxWrtCopies($targets[1]))->toBe(['first']);

    Carbon::setTestNow(Carbon::now()->addMinute());
    obxCommand(['--once' => true]);
    expect(obxWrtCopies($targets[0]))->toBe([])
        ->and(obxWrtCopies($targets[1]))->toBe(['second'])
        ->and(array_column(obxIntents(), 'status'))->toBe(['done', 'done']);
});

test('applied intents are pruned after the retention, dead letters are kept', function () {
    config()->set('laravel-mongo-auto-sync.outbox.retention_days', 2);
    config()->set('laravel-mongo-auto-sync.outbox.max_attempts', 1);
    obxStoreSubItem(obxNavigation(), 'kept two days');
    obxStoreWrtSource('dead');
    WrtTarget::$scope = fn () => throw new RuntimeException('dead');
    obxCommand(['--once' => true]);
    expect(array_column(obxIntents(), 'status'))->toEqualCanonicalizing(['done', 'dead']);

    Carbon::setTestNow(Carbon::now()->addDays(2)->subSecond());
    expect(obxCommand(['--once' => true])[1])->toBe('')
        ->and(obxIntents())->toHaveCount(2);

    Carbon::setTestNow(Carbon::now()->addSecond());
    expect(obxCommand(['--once' => true])[1])->toContain('0 done, 0 retried, 0 dead, 0 stale, 1 pruned.')
        ->and(array_column(obxIntents(), 'status'))->toBe(['dead']);
});

test('an intent that does not hold a job fails without running anything', function () {
    $navigation = obxNavigation();
    obxStoreSubItem($navigation, 'tampered');
    DB::connection('mongodb')->getCollection('mongo_sync_outbox')->updateMany([], ['$set' => ['job' => serialize(['not a job'])]]);

    expect((new OutboxWorker('mongodb'))->process(10, 60)['retried'])->toBe(1)
        ->and(obxIntents()[0]['last_error']['class'])->toBe(DurableSyncException::class)
        ->and(obxCopies($navigation))->toBe([]);
});

test('the source write and its intent commit and roll back together in a transaction of the caller', function () {
    obxSkipUnlessReplicaSet();
    $navigation = obxNavigation();

    try {
        DB::connection('mongodb')->transaction(function () use ($navigation) {
            obxStoreSubItem($navigation, 'rolled back');
            expect(DB::connection('mongodb')->getCollection('mongo_sync_outbox')->countDocuments())->toBe(0);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }
    expect(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(0)
        ->and(obxIntents())->toBe([]);

    DB::connection('mongodb')->transaction(fn () => obxStoreSubItem($navigation, 'committed'));
    expect(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(1)
        ->and(obxIntents())->toHaveCount(1);
});

test('a failure after the source write inside the operation rolls back both the source and the intent', function () {
    obxSkipUnlessReplicaSet();
    $navigation = obxNavigation();
    // a "saved" listener runs after the observer recorded the intent, still inside the operation
    Event::listen('eloquent.saved: '.SubItem::class, fn () => throw new RuntimeException('failure after the write'));

    expect(fn () => obxStoreSubItem($navigation, 'never'))->toThrow(RuntimeException::class, 'failure after the write');
    expect(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(0)
        ->and(obxIntents())->toBe([]);
});

test('a failed plain save() rolls back the document and its intent and restores the instance', function () {
    obxSkipUnlessReplicaSet();
    $navigation = obxNavigation();
    $subItem = obxStoreSubItem($navigation, 'stored');
    $model = SubItem::find($subItem->id);
    $failing = true;
    Event::listen('eloquent.saved: '.SubItem::class, function () use (&$failing) {
        if ($failing) {
            throw new RuntimeException('failure after the save');
        }
    });

    $model->code = 'changed';
    expect(fn () => $model->save())->toThrow(RuntimeException::class, 'failure after the save');
    expect(DB::connection('mongodb')->getCollection('sub_items')->findOne([], OBX_TYPEMAP)['code'])->toBe('S')
        ->and(obxIntents())->toHaveCount(1)
        ->and($model->isDirty('code'))->toBeTrue();

    $failing = false;
    expect($model->save())->toBeTrue()
        ->and(obxIntents())->toHaveCount(2);
});

test('strict durable sync fails closed on a standalone server: nothing is written', function () {
    if (obxIsReplicaSet()) {
        test()->markTestSkipped('Needs a standalone server (the replica set variant simulates the topology).');
    }
    obxEnable(DurableSync::STRICT);
    $navigation = obxNavigation();

    expect(fn () => obxStoreSubItem($navigation, 'refused'))->toThrow(DurableSyncException::class, "durable_sync 'outbox' needs MongoDB transactions");
    expect(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(0)
        ->and(obxIntents())->toBe([]);
});

test('strict durable sync refuses a server without transactions before writing (simulated topology)', function () {
    obxEnable(DurableSync::STRICT);
    DurableSync::$transactionSupport = fn () => false;
    $navigation = obxNavigation();
    $subItem = new SubItem;
    $subItem->code = 'plain';

    expect(fn () => obxStoreSubItem($navigation, 'refused'))->toThrow(DurableSyncException::class, 'Tests\Models\SubItem was not written')
        ->and(fn () => $subItem->save())->toThrow(DurableSyncException::class)
        ->and(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(0)
        ->and(obxIntents())->toBe([]);

    // a model without targets owes nothing
    $target = new WrtTarget;
    $target->name = 'no targets';
    expect($target->save())->toBeTrue();

    // nothing is owed when the operation does not sync targets
    expect((new SubItem)->storeWithSync(new Request, ['text' => 'no sync', 'code' => 'S', 'href' => 'h', 'navigation' => obxMini($navigation)], ['sync_targets' => false])->exists)->toBeTrue()
        ->and(obxIntents())->toBe([]);
});

test('best-effort durable sync writes the intent right after the source on a server without transactions', function () {
    obxEnable(DurableSync::BEST_EFFORT);
    DurableSync::$transactionSupport = fn () => false;
    $navigation = obxNavigation();

    $subItem = obxStoreSubItem($navigation, 'best effort');
    expect(obxIntents())->toHaveCount(1);
    $subItem->code = 'plain save';
    $subItem->save();
    expect(obxIntents())->toHaveCount(2);

    obxCommand(['--once' => true]);
    expect(obxCopies($navigation))->toBe(['best effort']);
});

test('an invalid durable_sync value is refused', function () {
    config()->set('laravel-mongo-auto-sync.durable_sync', 'queue');

    expect(fn () => obxStoreSubItem(obxNavigation(), 'x'))->toThrow(InvalidConfigurationException::class, "The durable_sync option must be false, 'outbox' or 'outbox_best_effort'.");
});

test('durable sync needs MongoDB connections', function () {
    config()->set('database.connections.con_sql', ['driver' => 'sqlite', 'database' => ':memory:']);

    expect(fn () => DurableSync::record((new SubItem)->setConnection('con_sql'), 'navigation', [], [], [], 'save'))
        ->toThrow(InvalidConfigurationException::class, 'Durable sync needs a MongoDB connection')
        ->and(fn () => (new OutboxWorker('con_sql'))->claim(60))
        ->toThrow(InvalidConfigurationException::class, "The outbox needs a MongoDB connection, 'con_sql' is not one.")
        ->and(DurableSync::supportsTransactions(DB::connection('con_sql')))->toBeFalse();
});

test('the outbox collection name comes from the configuration', function () {
    config()->set('laravel-mongo-auto-sync.outbox.collection', 'custom_outbox');
    DB::connection('mongodb')->getCollection('custom_outbox')->deleteMany([]);

    obxStoreSubItem(obxNavigation(), 'custom');

    expect(DB::connection('mongodb')->getCollection('custom_outbox')->countDocuments())->toBe(1)
        ->and(obxIntents())->toBe([]);
    DB::connection('mongodb')->getCollection('custom_outbox')->drop();
});

test('repairs of mongo-sync:sync-collection go through the outbox too', function () {
    Queue::fake();
    $navigation = obxNavigation();
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    obxStoreSubItem($navigation, 'repaired');
    DB::connection('mongodb')->getCollection('navigation')->updateOne([], ['$set' => ['sub_items' => []]]);
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);

    $this->artisan('mongo-sync:sync-collection', ['model' => SubItem::class])->assertExitCode(0);

    Queue::assertNotPushed(SyncTargetJob::class);
    expect(obxIntents())->toHaveCount(1)
        ->and(obxIntents()[0]['operation'])->toBe('repair');
    obxCommand(['--once' => true]);
    expect(obxCopies($navigation))->toBe(['repaired']);
});

test('the worker command validates its options', function (array $options, string $message) {
    [$exitCode, $output] = obxCommand($options);

    expect($exitCode)->toBe(1)->and($output)->toContain($message);
})->with([
    'limit' => [['--limit' => '0'], '--limit must be an integer of at least 1.'],
    'lease' => [['--lease' => 'abc'], '--lease must be an integer of at least 1.'],
    'sleep' => [['--sleep' => '-1'], '--sleep must be an integer of at least 0.'],
    'max-batches' => [['--max-batches' => '1.5'], '--max-batches must be an integer of at least 0.'],
    'tenant without resolver' => [['--tenant' => ['t1']], '--tenant needs a context_resolver.'],
]);

test('the worker command creates the indexes', function () {
    DB::connection('mongodb')->getCollection('mongo_sync_outbox')->drop();

    [$exitCode, $output] = obxCommand(['--setup' => true]);
    obxCommand(['--setup' => true]);

    $indexes = array_map(fn ($index) => $index->getName(), iterator_to_array(DB::connection('mongodb')->getCollection('mongo_sync_outbox')->listIndexes()));
    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Outbox indexes on mongodb: mongo_sync_outbox_due, mongo_sync_outbox_lease, mongo_sync_outbox_retention.')
        ->and($indexes)->toEqualCanonicalizing(['_id_', 'mongo_sync_outbox_due', 'mongo_sync_outbox_lease', 'mongo_sync_outbox_retention']);
});

test('the worker command loops, sleeping when a batch finds nothing', function () {
    Sleep::fake();
    obxStoreSubItem(obxNavigation(), 'looped');

    [$exitCode, $output] = obxCommand(['--max-batches' => '4', '--sleep' => '2', '--lease' => '30', '--limit' => '5']);

    expect($exitCode)->toBe(0)->and($output)->toContain('1 done');
    Sleep::assertSleptTimes(2);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(2)->seconds()]);

    Sleep::fake();
    expect(obxCommand(['--stop-when-empty' => true])[0])->toBe(0);
    Sleep::assertNeverSlept();
});

test('enqueue overhead: one outbox upsert per relation and the transaction commit, nothing else', function () {
    obxSkipUnlessReplicaSet();
    $count = function (callable $operation): array {
        $connection = DB::connection('mongodb');
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $operation();
        $connection->disableQueryLog();
        $counts = [];
        foreach ($connection->getQueryLog() as $entry) {
            $command = json_decode($entry['query'], true);
            $name = array_key_first($command);
            $key = $name.' '.(is_string($command[$name]) ? $command[$name] : '');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    };
    $navigation = obxNavigation();
    Queue::fake();

    config()->set('laravel-mongo-auto-sync.durable_sync', false);
    $queued = $count(fn () => obxStoreSubItem($navigation, 'queued'));
    config()->set('laravel-mongo-auto-sync.durable_sync', DurableSync::STRICT);
    $durable = $count(fn () => obxStoreSubItem($navigation, 'durable'));

    $extra = [];
    foreach ($durable as $key => $n) {
        if ($n !== ($queued[$key] ?? 0)) {
            $extra[$key] = $n - ($queued[$key] ?? 0);
        }
    }
    expect($extra)->toBe(['commitTransaction ' => 1, 'update mongo_sync_outbox' => 1])
        ->and(array_diff_key($queued, $durable))->toBe([]);
});

test('with transactions available the write and its intent run in one transaction; the server has the last word', function () {
    obxEnable(DurableSync::STRICT);
    DurableSync::$transactionSupport = fn () => true;
    $navigation = obxNavigation();
    $model = new SubItem;
    $model->code = 'plain';

    if (obxIsReplicaSet()) {
        expect($model->save())->toBeTrue()
            ->and(obxStoreSubItem($navigation, 'stored')->exists)->toBeTrue()
            ->and(obxIntents())->toHaveCount(1);

        return;
    }
    // a standalone server refuses the transaction: nothing is written, the instance is not marked as stored
    expect(fn () => $model->save())->toThrow('Transaction numbers are only allowed on a replica set member or mongos')
        ->and($model->exists)->toBeFalse()
        ->and(fn () => obxStoreSubItem($navigation, 'refused'))->toThrow('Transaction numbers are only allowed on a replica set member or mongos')
        ->and(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(0)
        ->and(obxIntents())->toBe([]);
});
