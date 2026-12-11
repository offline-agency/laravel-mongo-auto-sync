<?php

use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MongoDB\Laravel\Connection as MongoConnection;
use Tests\Models\RegDoc;
use Tests\Models\RegTag;

/*
 * A SyncTargetJob dispatched inside a transaction (the caller's, or the one of the 'transaction' option) used to
 * be queued at once: a worker could run it before the commit, against the old state, or after a rollback.
 * It is queued after the commit, and dropped when the transaction rolls back.
 */

function afterCommitConnection(): MongoConnection
{
    $connection = DB::connection('mongodb');
    assert($connection instanceof MongoConnection);

    return $connection;
}

function afterCommitRequireReplicaSet(): void
{
    $hello = (array) afterCommitConnection()->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if (! isset($hello['setName'])) {
        test()->markTestSkipped('Transactions need a replica set (set MONGO_PORT to the rs0 member, see docs/compatibility/test-matrix.md).');
    }
}

/**
 * Whether a transaction was open on the connection each time a job ran (the sync queue runs a job when it is
 * pushed).
 *
 * @return ArrayObject<int, bool>
 */
function afterCommitJobs(): ArrayObject
{
    $jobs = new ArrayObject;
    Event::listen(JobProcessing::class, function () use ($jobs) {
        $jobs[] = afterCommitConnection()->getSession()?->isInTransaction() === true;
    });

    return $jobs;
}

function afterCommitRequest(string $tagId): Request
{
    return new Request(['name' => 'd', 'status' => 'draft', 'tags' => json_encode([['ref_id' => $tagId, 'name' => 't']])]);
}

/**
 * @return list<array<string, mixed>>
 */
function afterCommitCopies(): array
{
    return DB::connection('mongodb')->getCollection('reg_tags')
        ->findOne([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['docs'];
}

beforeEach(function () {
    afterCommitRequireReplicaSet();
    foreach (['reg_docs', 'reg_tags', 'ref_authors'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    // collections are not created inside a transaction on every server version
    DB::connection('mongodb')->getMongoDB()->createCollection('reg_docs');
    DB::connection('mongodb')->getMongoDB()->createCollection('ref_authors');
    $this->tag = (new RegTag)->storeWithSync(new Request(['name' => 't', 'docs' => '[]', 'kids' => '[]']));
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
});

afterEach(function () {
    $session = afterCommitConnection()->getSession();
    if ($session?->isInTransaction() === true) {
        afterCommitConnection()->rollBack();
    }
});

it('queues the job after the commit of the caller transaction', function () {
    $jobs = afterCommitJobs();

    afterCommitConnection()->transaction(function () use ($jobs) {
        (new RegDoc)->storeWithSync(afterCommitRequest($this->tag->id));
        expect($jobs->getArrayCopy())->toBe([]);
    });

    expect($jobs->getArrayCopy())->toBe([false])
        ->and(afterCommitCopies())->toHaveCount(1);
});

it('queues the job after the commit of the transaction option', function () {
    $jobs = afterCommitJobs();

    (new RegDoc)->storeWithSync(afterCommitRequest($this->tag->id), [], ['transaction' => true]);

    expect($jobs->getArrayCopy())->toBe([false])
        ->and(afterCommitCopies())->toHaveCount(1);
});

it('drops the job when the caller rolls the transaction back', function () {
    $jobs = afterCommitJobs();

    afterCommitConnection()->beginTransaction();
    (new RegDoc)->storeWithSync(afterCommitRequest($this->tag->id));
    afterCommitConnection()->rollBack();
    // a later transaction on the connection does not run it either
    afterCommitConnection()->transaction(fn () => DB::connection('mongodb')->getCollection('ref_authors')->insertOne(['name' => 'x'], ['session' => afterCommitConnection()->getSession()]));

    expect($jobs->getArrayCopy())->toBe([])
        ->and(RegDoc::count())->toBe(0)
        ->and(afterCommitCopies())->toBe([]);
});

it('drops the job when the transaction option rolls back', function () {
    $doc = (new RegDoc)->storeWithSync(afterCommitRequest($this->tag->id));
    $jobs = afterCommitJobs();
    // fails after the save of the source, once the observer recorded the job
    RegDoc::saved(function () {
        throw new RuntimeException('failed after the save');
    });

    expect(fn () => RegDoc::find($doc->id)->updateWithSync(new Request(['name' => 'changed', 'status' => 'draft', 'tags' => json_encode([['ref_id' => $this->tag->id, 'name' => 't']])]), [], ['transaction' => true]))
        ->toThrow(RuntimeException::class, 'failed after the save');
    // a later transaction on the connection does not run it either
    afterCommitConnection()->transaction(fn () => DB::connection('mongodb')->getCollection('ref_authors')->insertOne(['name' => 'x'], ['session' => afterCommitConnection()->getSession()]));

    expect($jobs->getArrayCopy())->toBe([])
        ->and(RegDoc::first()->name)->toBe('d')
        ->and(afterCommitConnection()->transactionLevel())->toBe(0)
        ->and(afterCommitCopies()[0]['name'])->toBe('d');
});

it('leaves the targets right when a failed caller transaction lets the job run at the next commit', function () {
    // laravel-mongodb does not report a failed transaction() to Laravel: the jobs registered in it run when the
    // next transaction on the connection commits. The job reloads the stored source, so it changes nothing.
    $jobs = afterCommitJobs();

    expect(fn () => afterCommitConnection()->transaction(function () {
        (new RegDoc)->storeWithSync(afterCommitRequest($this->tag->id));
        throw new RuntimeException('caller failed');
    }))->toThrow(RuntimeException::class, 'caller failed');
    afterCommitConnection()->transaction(fn () => DB::connection('mongodb')->getCollection('ref_authors')->insertOne(['name' => 'x'], ['session' => afterCommitConnection()->getSession()]));

    expect(RegDoc::count())->toBe(0)
        ->and(afterCommitCopies())->toBe([])
        ->and(count($jobs))->toBeLessThanOrEqual(1);
});
