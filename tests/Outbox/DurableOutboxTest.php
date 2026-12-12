<?php

require_once __DIR__.'/OutboxHelpers.php';

use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Http\Request;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\MongoAutoSync\Outbox\OutboxWorker;
use Tests\Context\TestTenantResolver;
use Tests\Models\SubItem;

/*
 * Durable background sync (F09): intents committed with the source write, applied at least once by the outbox
 * worker. Process crashes are simulated deterministically: an exception after the commit, or a worker that
 * claims / applies an intent and never acknowledges it, followed by a lease expiry (Carbon::setTestNow()).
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
 * A queue connection whose push fails: the process "dies" between the source write and the enqueue.
 */
function obxBrokenQueue(): void
{
    Queue::extend('obx_broken', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config): QueueContract
        {
            return new class extends NullQueue
            {
                public function push($job, $data = '', $queue = null)
                {
                    throw new RuntimeException('queue unavailable');
                }
            };
        }
    });
    config()->set('queue.connections.obx_broken', ['driver' => 'obx_broken']);
    config()->set('queue.default', 'obx_broken');
}

test('gap (durable sync off): a failed enqueue after the source write loses the target sync for good', function () {
    config()->set('laravel-mongo-auto-sync.durable_sync', false);
    obxBrokenQueue();
    $navigation = obxNavigation();

    expect(fn () => obxStoreSubItem($navigation, 'lost'))->toThrow(RuntimeException::class, 'queue unavailable');

    // the source is stored, nothing records that its target is owed a copy
    expect(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(1)
        ->and(obxCopies($navigation))->toBe([])
        ->and(obxIntents())->toBe([]);
});

test('a queue outage cannot lose the sync: the intent is stored with the source and the worker delivers it', function () {
    obxBrokenQueue();
    $navigation = obxNavigation();

    $subItem = obxStoreSubItem($navigation, 'durable');

    $intents = obxIntents();
    expect($intents)->toHaveCount(1)
        ->and($intents[0])->toMatchArray([
            'context' => ['connection' => 'mongodb', 'database' => config('database.connections.mongodb.database'), 'tenant' => null],
            'source_class' => SubItem::class,
            'source_id' => $subItem->id,
            'method' => 'navigation',
            'operation' => 'save',
            'revision' => 1, // the _sync_revision of the inserted source (stale-write protection)
            'current_ids' => [$navigation],
            'removed_ids' => [],
            'status' => 'pending',
            'attempts' => 0,
            'lease_owner' => null,
            'last_error' => null,
            'expire_at' => null,
        ])
        ->and($intents[0]['_id'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($intents[0]['next_attempt_at'])->toEqual(new UTCDateTime(Carbon::now()))
        ->and(obxCopies($navigation))->toBe([]);

    [$exitCode, $output] = obxCommand(['--once' => true]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('mongodb: 1 done, 0 retried, 0 dead, 0 stale, 0 pruned.')
        ->and(obxCopies($navigation))->toBe(['durable'])
        ->and(obxIntents()[0])->toMatchArray(['status' => 'done', 'attempts' => 1, 'lease_owner' => null, 'lease_expires_at' => null])
        ->and(obxIntents()[0]['expire_at'])->toEqual(new UTCDateTime(Carbon::now()->addDays(7)));
});

test('a crash right after the commit leaves the intent, delivered by the next worker run', function () {
    Queue::fake();
    $navigation = obxNavigation();
    // storeWithSync fires its event after the write committed: the process dies there
    Event::listen('eloquent.storeWithSync: '.SubItem::class, fn () => throw new RuntimeException('process died'));

    expect(fn () => obxStoreSubItem($navigation, 'after crash'))->toThrow(RuntimeException::class, 'process died');

    Queue::assertNothingPushed();
    expect(DB::connection('mongodb')->getCollection('sub_items')->countDocuments())->toBe(1)
        ->and(obxIntents())->toHaveCount(1)
        ->and(obxCopies($navigation))->toBe([]);

    obxCommand(['--once' => true]);

    expect(obxCopies($navigation))->toBe(['after crash']);
});

test('updates, moves and deletes are delivered as intents in order of creation', function () {
    $old = obxNavigation();
    $new = obxNavigation();
    $subItem = obxStoreSubItem($old, 'v1');
    obxCommand(['--once' => true]);

    $subItem = $subItem->updateWithSync(new Request, ['text' => 'v2', 'code' => 'S', 'href' => 'h', 'navigation' => obxMini($new)]);
    $intent = obxIntents()[1];
    expect($intent)->toMatchArray(['operation' => 'save', 'current_ids' => [$new], 'removed_ids' => [$old], 'status' => 'pending']);
    obxCommand(['--once' => true]);
    expect(obxCopies($old))->toBe([])->and(obxCopies($new))->toBe(['v2']);

    $subItem->destroyWithSync();
    expect(obxIntents()[2])->toMatchArray(['operation' => 'delete', 'current_ids' => [], 'removed_ids' => [$new]]);
    obxCommand(['--once' => true]);
    expect(obxCopies($new))->toBe([])
        ->and(array_column(obxIntents(), 'status'))->toBe(['done', 'done', 'done']);
});

test('a plain save() and delete() of a model with targets record their intents', function () {
    $navigation = obxNavigation();
    $subItem = obxStoreSubItem($navigation, 'plain');
    obxCommand(['--once' => true]);

    $model = SubItem::find($subItem->id);
    $model->code = 'changed';
    expect($model->save())->toBeTrue();
    expect(obxIntents())->toHaveCount(2);

    expect($model->delete())->toBeTrue();
    expect(obxIntents())->toHaveCount(3)
        ->and(obxIntents()[2]['operation'])->toBe('delete');
    obxCommand(['--once' => true]);
    expect(obxCopies($navigation))->toBe([]);
});

test('a crash after the apply and before the acknowledgement re-delivers the intent idempotently; the stale owner cannot mark it', function () {
    $navigation = obxNavigation();
    obxStoreSubItem($navigation, 'twice');

    $crashed = new OutboxWorker('mongodb', null, 'crashed-worker');
    $intent = $crashed->claim(60);
    $crashed->apply($intent);
    // ...the process dies here: no acknowledgement
    expect(obxCopies($navigation))->toBe(['twice'])
        ->and(obxIntents()[0])->toMatchArray(['status' => 'processing', 'lease_owner' => 'crashed-worker', 'attempts' => 1]);

    // the lease is still valid: nobody else takes it
    expect(obxCommand(['--once' => true])[1])->toBe('');

    Carbon::setTestNow(Carbon::now()->addSeconds(60));
    [, $output] = obxCommand(['--once' => true]);

    expect($output)->toContain('1 done')
        ->and(obxCopies($navigation))->toBe(['twice'])
        ->and(obxIntents()[0])->toMatchArray(['status' => 'done', 'attempts' => 2, 'lease_owner' => null]);

    // the first owner comes back: its acknowledgement and its failure report change nothing
    $before = obxIntents()[0];
    expect($crashed->ack($intent))->toBeFalse()
        ->and($crashed->fail($intent, new RuntimeException('late')))->toBe('stale')
        ->and(obxIntents()[0])->toEqual($before);
});

test('a crash in the middle of a batch: the next worker finishes the batch, the interrupted intent after its lease', function () {
    $navigations = [obxNavigation(), obxNavigation(), obxNavigation()];
    foreach ($navigations as $i => $navigation) {
        obxStoreSubItem($navigation, "item {$i}");
        Carbon::setTestNow(Carbon::now()->addSecond());
    }

    $crashed = new OutboxWorker('mongodb', null, 'crashed-worker');
    $first = $crashed->claim(60);
    $crashed->apply($first);
    expect($crashed->ack($first))->toBeTrue();
    $second = $crashed->claim(60);
    expect($second['current_ids'])->toBe([$navigations[1]]);
    // dies before applying the second intent

    $restarted = new OutboxWorker('mongodb');
    expect($restarted->process(10, 60))->toBe(['done' => 1, 'retried' => 0, 'dead' => 0, 'stale' => 0])
        ->and(obxCopies($navigations[1]))->toBe([])
        ->and(obxCopies($navigations[2]))->toBe(['item 2']);

    Carbon::setTestNow(Carbon::now()->addSeconds(60));
    expect($restarted->process(10, 60)['done'])->toBe(1)
        ->and(array_map(obxCopies(...), $navigations))->toBe([['item 0'], ['item 1'], ['item 2']])
        ->and(array_column(obxIntents(), 'attempts'))->toBe([1, 2, 1]);
});

test('two competing workers never hold the same intent: each intent is applied once', function () {
    $navigations = [obxNavigation(), obxNavigation()];
    obxStoreSubItem($navigations[0], 'first');
    Carbon::setTestNow(Carbon::now()->addSecond());
    obxStoreSubItem($navigations[1], 'second');

    $a = new OutboxWorker('mongodb', null, 'worker-a');
    $b = new OutboxWorker('mongodb', null, 'worker-b');
    $applied = [];
    $bStats = null;
    // barrier: while worker A applies its intent (the job reloads the source), worker B runs a whole batch
    Event::listen('eloquent.retrieved: '.SubItem::class, function (SubItem $subItem) use (&$applied, &$bStats, $b) {
        $applied[] = $subItem->id;
        if ($bStats === null) {
            $bStats = [];
            $bStats = $b->process(10, 60);
        }
    });

    expect($a->process(10, 60))->toBe(['done' => 1, 'retried' => 0, 'dead' => 0, 'stale' => 0])
        ->and($bStats)->toBe(['done' => 1, 'retried' => 0, 'dead' => 0, 'stale' => 0])
        ->and(count($applied))->toBe(2)
        ->and(array_unique($applied))->toHaveCount(2)
        ->and(array_column(obxIntents(), 'attempts'))->toBe([1, 1])
        ->and(obxCopies($navigations[0]))->toBe(['first'])
        ->and(obxCopies($navigations[1]))->toBe(['second']);
});

test('the tenant of an intent is never processed by the worker of another tenant', function () {
    $mongodb = config('database.connections.mongodb');
    config()->set('database.connections.tenant', $mongodb);
    config()->set('laravel-mongo-auto-sync.context_resolver', TestTenantResolver::class);
    $navigation = (string) new ObjectId;
    foreach (TestTenantResolver::TENANTS as $tenant) {
        TestTenantResolver::activate($tenant);
        obxReset('tenant');
        obxNavigation('tenant', $navigation);
        obxStoreSubItem($navigation, "value of {$tenant}", 'tenant');
    }
    TestTenantResolver::activate(null);
    $tenantIntents = function (string $tenant) use ($navigation) {
        TestTenantResolver::activate($tenant);
        $intents = obxIntents('tenant');
        $copies = obxCopies($navigation, 'tenant');
        TestTenantResolver::activate(null);

        return [array_column($intents, 'status'), $copies, array_column(array_column($intents, 'context'), 'tenant')];
    };

    // no tenant given: the intents of the tenants are not this worker's
    obxCommand(['--once' => true, '--connection' => ['tenant']]);
    expect($tenantIntents('t1'))->toBe([['pending'], [], ['t1']]);

    [$exitCode, $output] = obxCommand(['--once' => true, '--connection' => ['tenant'], '--tenant' => ['t1']]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('tenant (tenant t1): 1 done')
        ->and($tenantIntents('t1'))->toBe([['done'], ['value of t1'], ['t1']])
        ->and($tenantIntents('t2'))->toBe([['pending'], [], ['t2']]);

    obxCommand(['--once' => true, '--connection' => ['tenant'], '--tenant' => ['t2']]);
    expect($tenantIntents('t2'))->toBe([['done'], ['value of t2'], ['t2']]);
});
