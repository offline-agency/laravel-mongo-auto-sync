<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\StlSoftSource;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

/*
 * Roadmap B (B1): a writer that read an older state of a source must not overwrite the copy of a newer state on its
 * targets, nor add back a copy removed meanwhile. Every interleaving is forced with a barrier (the model's saved or
 * retrieved event: the second writer runs to completion inside the first one), never with timing. The raw target
 * documents are asserted.
 */

const STL_TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'stl_soft_sources'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

/**
 * @return array<string, mixed>
 */
function stlRaw(string $collection, mixed $id, string $connection = 'mongodb'): array
{
    $document = DB::connection($connection)->getCollection($collection)->findOne(['_id' => $id instanceof ObjectId ? $id : (is_string($id) && strlen($id) === 24 ? new ObjectId($id) : $id)], STL_TYPEMAP);

    return is_array($document) ? $document : [];
}

/**
 * @return list<ObjectId>
 */
function stlTargets(int $count, string $connection = 'mongodb'): array
{
    $ids = [];
    foreach (range(1, $count) as $i) {
        $ids[] = $id = new ObjectId;
        DB::connection($connection)->getCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => "T{$i}"]);
    }

    return $ids;
}

/**
 * The names of the copies on the target (EmbedsMany 'sources'), in stored order.
 *
 * @return list<string>
 */
function stlCopies(ObjectId $target, string $connection = 'mongodb'): array
{
    return array_map(fn (array $copy) => $copy['name'], stlRaw('wrt_targets', $target, $connection)['sources'] ?? []);
}

/**
 * The name of the copy of the EmbedsOne 'main_source' of the target (null when it holds none).
 */
function stlMain(ObjectId $target): ?string
{
    return stlRaw('wrt_targets', $target)['main_source']['name'] ?? null;
}

/**
 * The entry of the source $source in $method of the target's _sync_refs.
 *
 * @return array<string, mixed>|null
 */
function stlEntry(ObjectId $target, string $method, string $source, string $connection = 'mongodb'): ?array
{
    foreach (stlRaw('wrt_targets', $target, $connection)[MDModel::SYNC_REFS] ?? [] as $entry) {
        if ($entry['m'] === $method && $entry['id'] === $source) {
            return $entry;
        }
    }

    return null;
}

/**
 * The relationship payload of a WrtSource: EmbedsMany 'targets' and EmbedsOne 'main'.
 *
 * @param  list<ObjectId>  $targets
 * @return array<string, string>
 */
function stlPayload(string $name, array $targets, ?ObjectId $main): array
{
    return [
        'name' => $name,
        'targets' => json_encode(array_map(fn (ObjectId $id) => ['ref_id' => (string) $id, 'name' => 'T'], $targets)),
        'main' => $main === null ? '[]' : json_encode([['ref_id' => (string) $main, 'name' => 'M']]),
    ];
}

/**
 * Write the source without target sync (a writer whose own sync has not run yet): a new revision.
 *
 * @param  array<string, mixed>  $attributes
 */
function stlWrite(string $id, array $attributes, string $class = WrtSource::class): void
{
    // outside the global scopes (soft deletes, the scope of the test)
    /** @var MDModel $source */
    $source = (new $class)->newQueryWithoutScopes()->findOrFail($id);
    $source->withoutTargetSync(fn (MDModel $model) => $model->forceFill($attributes)->save());
}

/**
 * @param  array<int, ObjectId>  $targets
 * @return list<array<string, string>>|array<string, string>|null
 */
function stlRefs(string $method, array $targets): ?array
{
    $refs = array_map(fn (ObjectId $id) => ['ref_id' => (string) $id, 'name' => 'T'], array_values($targets));

    return $method === 'main' ? ($refs[0] ?? null) : $refs;
}

/**
 * The SyncTargetJob of the source for $method, with the incarnation the source has now.
 *
 * @param  list<ObjectId>  $current
 * @param  list<ObjectId>  $removed
 */
function stlJob(string $id, string $method, array $current, array $removed = [], string $class = WrtSource::class, string $collection = 'wrt_sources'): SyncTargetJob
{
    $relation = array_intersect_key((new $class)->getMongoRelation()[$method], array_flip(['modelTarget', 'methodOnTarget', 'modelOnTarget', 'typeOnTarget']));

    return new SyncTargetJob($class, $id, $method, $relation, array_map('strval', $current), array_map('strval', $removed), [], [], null, stlRaw($collection, $id)[MDModel::SYNC_EPOCH] ?? null);
}

/**
 * Run $barrier once, the first time a WrtSource is hydrated from now on (a job reading the source).
 */
function stlOnRetrieved(callable $barrier, string $class = WrtSource::class): void
{
    $fired = false;
    $class::retrieved(function () use (&$fired, $barrier) {
        if (! $fired) {
            $fired = true;
            $barrier();
        }
    });
}

it('keeps the copies of the newer state when two synchronous updates of a source interleave', function () {
    [$many, $one] = stlTargets(2);
    $id = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', [$many], $one))->id;
    $a = WrtSource::findOrFail($id);
    $b = WrtSource::findOrFail($id);
    $fired = false;
    WrtSource::saved(function (WrtSource $saved) use (&$fired, $a, $b) {
        if (! $fired && $saved === $a) {
            $fired = true;
            // B saves v3 and writes its copies between the save of A (v2) and the target writes of A
            $b->updateWithSync(new Request, ['name' => 'v3'], ['request_type' => 'partial']);
        }
    });

    $a->updateWithSync(new Request, ['name' => 'v2'], ['request_type' => 'partial']);

    expect($fired)->toBeTrue()
        ->and(stlRaw('wrt_sources', $id)['name'])->toBe('v3')
        ->and(stlCopies($many))->toBe(['v3'])
        ->and(stlMain($one))->toBe('v3')
        ->and(stlRaw('wrt_sources', $id)[MDModel::SYNC_REVISION])->toBe(3)
        ->and(stlEntry($many, 'sources', $id))->toMatchArray(['r' => 3, 's' => 1])
        ->and(stlEntry($one, 'main_source', $id))->toMatchArray(['r' => 3, 's' => 1]);
});

it('keeps the copies of the newer state when a delayed job resumes after a newer job', function (string $method) {
    [$target] = stlTargets(1);
    $id = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', $method === 'targets' ? [$target] : [], $method === 'main' ? $target : null))->id;
    stlWrite($id, ['name' => 'v2']);
    $stale = stlJob($id, $method, [$target]);
    // the stale job reads v2; before it writes, v3 is saved and its job runs to completion
    stlOnRetrieved(function () use ($id, $method, $target) {
        stlWrite($id, ['name' => 'v3']);
        stlJob($id, $method, [$target])->handle();
    });

    $stale->handle();

    expect($method === 'targets' ? stlCopies($target) : [stlMain($target)])->toBe(['v3'])
        ->and(stlEntry($target, $method === 'targets' ? 'sources' : 'main_source', $id))->toMatchArray(['r' => 3, 's' => 1]);

    // replayed (a retry, a duplicate): the same state, nothing changes
    $before = stlRaw('wrt_targets', $target);
    stlJob($id, $method, [$target])->handle();
    $after = stlRaw('wrt_targets', $target);
    unset($before['updated_at'], $after['updated_at']);
    expect($after)->toEqual($before);
})->with(['EmbedsMany target' => 'targets', 'EmbedsOne target' => 'main']);

it('does not add back a copy that a newer job removed', function (string $method) {
    [$target] = stlTargets(1);
    $id = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', $method === 'targets' ? [$target] : [], $method === 'main' ? $target : null))->id;
    $stale = stlJob($id, $method, [$target]);
    // the stale job reads the source while it still references the target; then the reference is removed and the
    // job of that removal runs
    stlOnRetrieved(function () use ($id, $method, $target) {
        stlWrite($id, [$method => $method === 'main' ? null : []]);
        stlJob($id, $method, [], [$target])->handle();
    });

    $stale->handle();

    $field = $method === 'targets' ? 'sources' : 'main_source';
    expect(stlRaw('wrt_targets', $target)[$field] ?? null)->toBe($method === 'targets' ? [] : null)
        ->and(stlEntry($target, $field, $id))->toMatchArray(['r' => 2, 's' => 0]);
})->with(['EmbedsMany target' => 'targets', 'EmbedsOne target' => 'main']);

it('leaves the copy on the last target only when the jobs of a move A -> B -> C run out of order', function (string $method) {
    [$ta, $tb, $tc] = stlTargets(3);
    $id = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', $method === 'targets' ? [$ta] : [], $method === 'main' ? $ta : null))->id;
    stlWrite($id, [$method => stlRefs($method, [$tb])]);
    $moveToB = stlJob($id, $method, [$tb], [$ta]);
    // the job of A -> B reads the source at B; the source moves to C and the job of B -> C runs first
    stlOnRetrieved(function () use ($id, $method, $tb, $tc) {
        stlWrite($id, [$method => stlRefs($method, [$tc])]);
        stlJob($id, $method, [$tc], [$tb])->handle();
    });

    $moveToB->handle();

    $field = $method === 'targets' ? 'sources' : 'main_source';
    $holds = fn (ObjectId $target) => $method === 'targets' ? count(stlCopies($target)) : (stlMain($target) === null ? 0 : 1);
    expect([$holds($ta), $holds($tb), $holds($tc)])->toBe([0, 0, 1])
        ->and(stlEntry($tb, $field, $id))->toMatchArray(['r' => 3, 's' => 0])
        ->and(stlEntry($tc, $field, $id))->toMatchArray(['r' => 3, 's' => 1]);
})->with(['EmbedsMany target' => 'targets', 'EmbedsOne target' => 'main']);

it('does not add back the copies of a deleted source', function (string $delete) {
    [$many, $one] = stlTargets(2);
    $source = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', [$many], $one));
    $id = $source->id;
    $epoch = stlRaw('wrt_sources', $id)[MDModel::SYNC_EPOCH];
    $stale = [stlJob($id, 'targets', [$many]), stlJob($id, 'main', [$one])];
    // the stale jobs read the source; it is deleted (synchronously, or by its queued jobs) before they write
    stlOnRetrieved(function () use ($id, $delete, $many, $one) {
        if ($delete === 'sync') {
            config()->set('laravel-mongo-auto-sync.clean_embeds_one_targets', true);
            WrtSource::findOrFail($id)->destroyWithSync();

            return;
        }
        $jobs = [stlJob($id, 'targets', [], [$many]), stlJob($id, 'main', [], [$one])];
        DB::connection('mongodb')->getCollection('wrt_sources')->deleteOne(['_id' => new ObjectId($id)]);
        array_walk($jobs, fn (SyncTargetJob $job) => $job->handle());
    });

    array_walk($stale, fn (SyncTargetJob $job) => $job->handle());

    expect(stlCopies($many))->toBe([])
        ->and(stlEntry($many, 'sources', $id))->toMatchArray(['s' => -1, 'e' => $epoch])
        ->and(stlMain($one))->toBeNull()
        ->and(stlEntry($one, 'main_source', $id))->toMatchArray(['s' => -1, 'e' => $epoch]);
})->with(['synchronous destroyWithSync' => 'sync', 'queued deletion jobs' => 'queue']);

it('writes the copies of a source inserted again with the id of a deleted one, and refuses the stale writer of the deleted one', function () {
    [$target] = stlTargets(1);
    $first = (new WrtSource)->storeWithSync(new Request, stlPayload('first life', [$target], null));
    $id = $first->id;
    $firstEpoch = stlRaw('wrt_sources', $id)[MDModel::SYNC_EPOCH];
    $stale = stlJob($id, 'targets', [$target]);
    // the stale job reads the first incarnation; it is deleted, inserted again with the same _id and synced
    stlOnRetrieved(function () use ($id, $target) {
        WrtSource::findOrFail($id)->destroyWithSync();
        expect(stlCopies($target))->toBe([]);
        $again = new WrtSource;
        $again->setAttribute('_id', new ObjectId($id));
        $again->storeWithSync(new Request, stlPayload('second life', [$target], null));
    });

    $stale->handle();

    $secondEpoch = stlRaw('wrt_sources', $id)[MDModel::SYNC_EPOCH];
    expect($secondEpoch)->not->toBe($firstEpoch)
        ->and(stlCopies($target))->toBe(['second life'])
        ->and(stlEntry($target, 'sources', $id))->toMatchArray(['r' => 1, 'e' => $secondEpoch, 's' => 1, 'd' => [$firstEpoch]]);
});

it('keeps the copies and entries of the other sources of a target, and its own fields', function () {
    [$target] = stlTargets(1);
    $one = (new WrtSource)->storeWithSync(new Request, stlPayload('one v1', [$target], $target));
    $two = (new WrtSource)->storeWithSync(new Request, stlPayload('two v1', [$target], null));
    $three = (new WrtSource)->storeWithSync(new Request, stlPayload('three v1', [$target], null));
    stlWrite($one->id, ['name' => 'one v2']);
    $stale = stlJob($one->id, 'targets', [$target]);
    stlOnRetrieved(function () use ($one, $two, $target) {
        stlWrite($one->id, ['name' => 'one v3']);
        stlJob($one->id, 'targets', [$target])->handle();
        WrtSource::findOrFail($two->id)->updateWithSync(new Request, ['name' => 'two v2'], ['request_type' => 'partial']);
    });

    $stale->handle();

    $stored = stlRaw('wrt_targets', $target);
    expect(stlCopies($target))->toBe(['one v3', 'two v2', 'three v1'])
        ->and($stored['name'])->toBe('T1')
        ->and(stlMain($target))->toBe('one v1')
        ->and(array_map(fn (array $entry) => [$entry['m'], $entry['id'], $entry['r'], $entry['s']], $stored[MDModel::SYNC_REFS]))->toEqualCanonicalizing([
            ['sources', $one->id, 3, 1],
            ['main_source', $one->id, 1, 1],
            ['sources', $two->id, 2, 1],
            ['sources', $three->id, 1, 1],
        ]);
});

it('stamps the copies of a source written before 4.2 (no revision, no incarnation, copies without entry)', function () {
    [$many, $one] = stlTargets(2);
    $id = new ObjectId;
    // 4.1.0 documents: a source without revision nor incarnation, targets with its copies and no _sync_refs
    DB::connection('mongodb')->getCollection('wrt_sources')->insertOne(['_id' => $id, 'name' => 'legacy', 'targets' => [['ref_id' => (string) $many, 'name' => 'T']], 'main' => ['ref_id' => (string) $one, 'name' => 'M']]);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $many], ['$set' => ['sources' => [['ref_id' => (string) $id, 'name' => 'legacy']]]]);
    DB::connection('mongodb')->getCollection('wrt_targets')->updateOne(['_id' => $one], ['$set' => ['main_source' => ['ref_id' => (string) $id, 'name' => 'legacy']]]);

    WrtSource::findOrFail((string) $id)->updateWithSync(new Request, ['name' => 'upgraded'], ['request_type' => 'partial']);

    expect(stlRaw('wrt_sources', $id))->toHaveKey(MDModel::SYNC_REVISION, 1)->not->toHaveKey(MDModel::SYNC_EPOCH)
        ->and(stlCopies($many))->toBe(['upgraded'])
        ->and(stlMain($one))->toBe('upgraded')
        ->and(stlEntry($many, 'sources', (string) $id))->toBe(['m' => 'sources', 'id' => (string) $id, 'r' => 1, 'e' => null, 's' => 1]);

    // a job queued by 4.1 (payload version 2, no incarnation) that no longer finds the source: a deletion of the
    // incarnation of the entry
    $job = stlJob((string) $id, 'targets', [], [$many]);
    $job->payloadVersion = 2;
    $job->sourceEpoch = null;
    DB::connection('mongodb')->getCollection('wrt_sources')->deleteOne(['_id' => $id]);
    $job->handle();

    expect(stlCopies($many))->toBe([])
        ->and(stlEntry($many, 'sources', (string) $id))->toMatchArray(['r' => 1, 'e' => null, 's' => -1]);
});

it('keeps the revisions of the same ids in two databases apart', function () {
    $mongodb = config('database.connections.mongodb');
    config()->set('database.connections.stl_tenant', array_merge($mongodb, ['database' => $mongodb['database'].'_stl']));
    DB::purge('stl_tenant');
    foreach (['wrt_targets', 'wrt_sources'] as $collection) {
        DB::connection('stl_tenant')->getCollection($collection)->drop();
    }
    $target = new ObjectId;
    $sourceId = new ObjectId;
    foreach (['mongodb', 'stl_tenant'] as $connection) {
        DB::connection($connection)->getCollection('wrt_targets')->insertOne(['_id' => $target, 'name' => 'T']);
        $source = (new WrtSource)->setConnection($connection);
        $source->setAttribute('_id', $sourceId);
        $source->storeWithSync(new Request, stlPayload("{$connection} v1", [$target], null));
    }
    // the tenant database's source reaches revision 4; the default one stays at 1
    foreach ([2, 3, 4] as $version) {
        WrtSource::on('stl_tenant')->findOrFail((string) $sourceId)->updateWithSync(new Request, ['name' => "stl_tenant v{$version}"], ['request_type' => 'partial']);
    }

    WrtSource::findOrFail((string) $sourceId)->updateWithSync(new Request, ['name' => 'mongodb v2'], ['request_type' => 'partial']);

    expect(stlCopies($target))->toBe(['mongodb v2'])
        ->and(stlEntry($target, 'sources', (string) $sourceId))->toMatchArray(['r' => 2])
        ->and(stlCopies($target, 'stl_tenant'))->toBe(['stl_tenant v4'])
        ->and(stlEntry($target, 'sources', (string) $sourceId, 'stl_tenant'))->toMatchArray(['r' => 4]);
    DB::connection('stl_tenant')->getDatabase()->drop();
});

it('removes the copies of a soft-deleted source at its revision and writes them back when it is restored', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.clean_embeds_one_targets', true);
    [$many, $one] = stlTargets(2);
    $source = (new StlSoftSource)->storeWithSync(new Request, stlPayload('v1', [$many], $one));
    $id = $source->id;
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    StlSoftSource::findOrFail($id)->destroyWithSync();

    expect(stlRaw('stl_soft_sources', $id))->toHaveKey('deleted_at')
        ->and(stlCopies($many))->toBe([])
        ->and(stlEntry($many, 'sources', $id))->toMatchArray(['r' => 2, 's' => 0])
        ->and(stlMain($one))->toBeNull()
        ->and(stlEntry($one, 'main_source', $id))->toMatchArray(['r' => 2, 's' => 0]);

    $restored = StlSoftSource::withTrashed()->findOrFail($id);
    $restored->restore();
    $restored->updateWithSync(new Request, ['name' => 'v2'], ['request_type' => 'partial']);

    expect(stlCopies($many))->toBe(['v2'])
        ->and(stlMain($one))->toBe('v2')
        ->and(stlEntry($many, 'sources', $id))->toMatchArray(['r' => 4, 's' => 1]);
})->with(['synchronous' => false, 'background' => true]);

it('reads the state of a source that enters its scope between the reads of a job', function () {
    [$target] = stlTargets(1);
    $id = (new WrtSource)->storeWithSync(new Request, stlPayload('hidden', [$target], null))->id;
    WrtSource::$scope = fn ($query) => $query->where('name', 'visible');
    // the scoped read misses the source; the unscoped read hydrates it, and the barrier makes it visible (a new
    // revision): the job reads again at that revision
    stlOnRetrieved(fn () => stlWrite($id, ['name' => 'visible']));

    stlJob($id, 'targets', [$target])->handle();

    expect(stlCopies($target))->toBe(['visible'])
        ->and(stlEntry($target, 'sources', $id))->toMatchArray(['r' => 2, 's' => 1]);
});

it('writes nothing when the source changes at every read of the job', function () {
    [$target] = stlTargets(1);
    $id = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', [$target], null))->id;
    WrtSource::$scope = fn ($query) => $query->where('name', 'never');
    $reads = 0;
    WrtSource::retrieved(function () use ($id, &$reads) {
        $reads++;
        DB::connection('mongodb')->getCollection('wrt_sources')->updateOne(['_id' => new ObjectId($id)], ['$inc' => [MDModel::SYNC_REVISION => 1]]);
    });

    stlJob($id, 'targets', [$target])->handle();

    expect($reads)->toBe(5)
        ->and(stlCopies($target))->toBe(['v1'])
        ->and(stlEntry($target, 'sources', $id))->toMatchArray(['r' => 1, 's' => 1]);
});

it('writes the stored state when the source is deleted between its save and its target writes', function () {
    [$target] = stlTargets(1);
    $source = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', [$target], null));
    $epoch = stlRaw('wrt_sources', $source->id)[MDModel::SYNC_EPOCH];
    $fired = false;
    WrtSource::saved(function (WrtSource $saved) use (&$fired, $source) {
        if (! $fired && $saved === $source) {
            $fired = true;
            DB::connection('mongodb')->getCollection('wrt_sources')->deleteOne(['_id' => new ObjectId($source->id)]);
        }
    });

    $source->updateWithSync(new Request, ['name' => 'v2'], ['request_type' => 'partial']);

    expect(stlCopies($target))->toBe([])
        ->and(stlEntry($target, 'sources', $source->id))->toMatchArray(['s' => -1, 'e' => $epoch]);
});

it('hides the sync bookkeeping fields from the array form of a model', function () {
    [$target] = stlTargets(1);
    $source = (new WrtSource)->storeWithSync(new Request, stlPayload('v1', [$target], null));

    expect(WrtSource::findOrFail($source->id)->toArray())->toHaveKey(MDModel::SYNC_REVISION)->not->toHaveKey(MDModel::SYNC_EPOCH)
        ->and(WrtTarget::findOrFail((string) $target)->toArray())->not->toHaveKey(MDModel::SYNC_REFS)
        ->and(WrtTarget::findOrFail((string) $target)->getAttribute(MDModel::SYNC_REFS))->toHaveCount(1);
});
