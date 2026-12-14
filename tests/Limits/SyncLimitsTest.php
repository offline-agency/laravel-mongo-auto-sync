<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectId;
use MongoDB\Collection;
use MongoDB\Driver\Exception\Exception as DriverException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\SyncLimitExceededException;
use Tests\Models\WrtSource;

/*
 * Growth limits (roadmap G): opt-in, checked before the first write they guard, never a silent truncation.
 */

const LIM_MAX_BSON = 16777216;

function limCollection(string $name): Collection
{
    return DB::connection('mongodb')->getCollection($name);
}

/** @return list<string> */
function limTargets(int $count, array $extra = []): array
{
    $documents = [];
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $id = new ObjectId;
        $documents[] = ['_id' => $id, 'name' => "T{$i}", 'sources' => []] + $extra;
        $ids[] = (string) $id;
    }
    foreach (array_chunk($documents, 500) as $chunk) {
        limCollection('wrt_targets')->insertMany($chunk);
    }

    return $ids;
}

/** @param list<string> $targets */
function limPayload(array $targets, string $name = 'S'): array
{
    return [
        'name' => $name,
        'main' => '[]',
        'targets' => json_encode(array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $targets)),
    ];
}

/** @return array<string, array<string, mixed>> the stored targets by _id, raw */
function limStoredTargets(): array
{
    $stored = [];
    foreach (limCollection('wrt_targets')->find([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]) as $document) {
        $stored[(string) $document['_id']] = $document;
    }

    return $stored;
}

function limCopies(array $target): int
{
    return count($target['sources'] ?? []);
}

/** A target whose BSON size is LIM_MAX_BSON - $free bytes. */
function limHugeTarget(int $free): string
{
    $id = new ObjectId;
    $document = ['_id' => $id, 'name' => 'BIG', 'sources' => [], 'padding' => ''];
    $base = strlen((string) Document::fromPHP($document));
    $document['padding'] = str_repeat('x', LIM_MAX_BSON - $free - $base);
    expect(strlen((string) Document::fromPHP($document)))->toBe(LIM_MAX_BSON - $free);
    limCollection('wrt_targets')->insertOne($document);

    return (string) $id;
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'jobs', 'failed_jobs'] as $collection) {
        limCollection($collection)->drop();
    }
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    config()->set('laravel-mongo-auto-sync.limits', []);
});

it('changes nothing by default: a high fan-out is written in full', function () {
    $targets = limTargets(1200);

    $source = (new WrtSource)->storeWithSync(new Request, limPayload($targets));

    $stored = limStoredTargets();
    expect($stored)->toHaveCount(1200);
    foreach ($stored as $target) {
        expect($target['sources'])->toHaveCount(1)
            ->and((string) $target['sources'][0]['ref_id'])->toBe((string) $source->id);
    }
});

it('accepts a fan-out up to max_targets_per_write', function (int $count) {
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 100);
    $targets = limTargets($count);

    (new WrtSource)->storeWithSync(new Request, limPayload($targets));

    expect(limCollection('wrt_sources')->countDocuments())->toBe(1);
    foreach (limStoredTargets() as $target) {
        expect(limCopies($target))->toBe(1);
    }
})->with([0, 1, 10, 100]);

it('rejects a fan-out over max_targets_per_write before anything is written', function () {
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 100);
    $targets = limTargets(101);

    expect(fn () => (new WrtSource)->storeWithSync(new Request, limPayload($targets)))
        ->toThrow(SyncLimitExceededException::class, "Sync limit 'max_targets_per_write' exceeded: relationship 'targets' of Tests\\Models\\WrtSource would write its copy on 101 target documents (limit 100). Nothing was written.");

    expect(limCollection('wrt_sources')->countDocuments())->toBe(0);
    foreach (limStoredTargets() as $target) {
        expect(limCopies($target))->toBe(0);
    }
});

it('reports the limit as an InvalidRequestException with its counts and no id', function () {
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 2);
    $targets = limTargets(3);

    try {
        (new WrtSource)->storeWithSync(new Request, limPayload($targets));
        $this->fail('no exception');
    } catch (InvalidRequestException $e) {
        expect($e)->toBeInstanceOf(SyncLimitExceededException::class)
            ->and($e->limit)->toBe('max_targets_per_write')
            ->and($e->maximum)->toBe(2)
            ->and($e->actual)->toBe(3);
        foreach ($targets as $id) {
            expect($e->getMessage())->not->toContain($id);
        }
    }
});

it('counts duplicate ids once against the fan-out and every document against the payload size', function () {
    [$target] = limTargets(1);
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 1);

    $source = (new WrtSource)->storeWithSync(new Request, limPayload([$target, $target]));

    // the source stores the payload as sent (two entries), the target holds one copy of the source
    $raw = limCollection('wrt_sources')->findOne([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    expect($raw['targets'])->toHaveCount(2)
        ->and(limCopies(limStoredTargets()[$target]))->toBe(1)
        ->and((string) limStoredTargets()[$target]['sources'][0]['ref_id'])->toBe((string) $source->id);

    config()->set('laravel-mongo-auto-sync.limits.max_relationship_items', 1);
    expect(fn () => (new WrtSource)->storeWithSync(new Request, limPayload([$target, $target], 'second')))
        ->toThrow(SyncLimitExceededException::class, "Sync limit 'max_relationship_items' exceeded: relationship 'targets' holds 2 documents (limit 1). Nothing was written.");
    expect(limCollection('wrt_sources')->countDocuments())->toBe(1)
        ->and(limCopies(limStoredTargets()[$target]))->toBe(1);
});

it('limits an update to the targets that receive the copy, not to those it cleans', function () {
    $targets = limTargets(6);
    $source = (new WrtSource)->storeWithSync(new Request, limPayload(array_slice($targets, 0, 5)));
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 2);

    // 5 stored targets are cleaned, 1 receives the copy
    $source = WrtSource::find($source->id);
    $source->updateWithSync(new Request, limPayload([$targets[5]], 'renamed'));
    $stored = limStoredTargets();
    expect(limCopies($stored[$targets[5]]))->toBe(1)
        ->and(limCopies($stored[$targets[0]]))->toBe(0);

    // 3 targets: rejected, the stored source and its targets are unchanged
    $source = WrtSource::find($source->id);
    expect(fn () => $source->updateWithSync(new Request, limPayload(array_slice($targets, 0, 3), 'again')))
        ->toThrow(SyncLimitExceededException::class);
    expect(limCollection('wrt_sources')->findOne()['name'])->toBe('renamed')
        ->and(limCopies(limStoredTargets()[$targets[0]]))->toBe(0)
        ->and(limCopies(limStoredTargets()[$targets[5]]))->toBe(1);
});

it('counts the stored targets a partial request refreshes', function () {
    $targets = limTargets(3);
    $source = (new WrtSource)->storeWithSync(new Request, limPayload($targets));
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 2);

    $source = WrtSource::find($source->id);
    expect(fn () => $source->updateWithSync(new Request, ['name' => 'partial'], ['request_type' => 'partial']))
        ->toThrow(SyncLimitExceededException::class, 'would write its copy on 3 target documents (limit 2)');
    expect(limCollection('wrt_sources')->findOne()['name'])->toBe('S');

    // without target sync nothing is written on the targets: no limit applies
    WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'partial'], ['request_type' => 'partial', 'sync_targets' => false]);
    expect(limCollection('wrt_sources')->findOne()['name'])->toBe('partial');
});

it('rejects a target list over max_embedded_copies before anything is written', function () {
    [$target] = limTargets(1);
    $first = (new WrtSource)->storeWithSync(new Request, limPayload([$target], 'one'));
    (new WrtSource)->storeWithSync(new Request, limPayload([$target], 'two'));
    config()->set('laravel-mongo-auto-sync.limits.max_embedded_copies', 2);

    expect(fn () => (new WrtSource)->storeWithSync(new Request, limPayload([$target], 'three')))
        ->toThrow(SyncLimitExceededException::class, "Sync limit 'max_embedded_copies' exceeded: 'sources' of a Tests\\Models\\WrtTarget document would hold 3 copies (limit 2). Nothing was written.");
    expect(limCollection('wrt_sources')->countDocuments())->toBe(2)
        ->and(limCopies(limStoredTargets()[$target]))->toBe(2);

    // a source already on the target replaces its own copy: the list does not grow
    WrtSource::find($first->id)->updateWithSync(new Request, limPayload([$target], 'one again'));
    $names = array_column(limStoredTargets()[$target]['sources'], 'name');
    sort($names);
    expect($names)->toBe(['one again', 'two']);
});

it('surfaces the driver error of a target that would exceed 16 MB, after the source was saved', function () {
    $huge = limHugeTarget(10);

    // no limit: the target write fails on the server and the error reaches the caller (no silent success); without a
    // transaction the source document saved before the target write stays
    expect(limDriverError(fn () => (new WrtSource)->storeWithSync(new Request, limPayload([$huge]))))
        ->toContain('Resulting document after update is larger than 16777216');
    expect(limCollection('wrt_sources')->countDocuments())->toBe(1)
        ->and(limCopies(limStoredTargets()[$huge]))->toBe(0);
});

it('rejects a target near 16 MB with max_target_document_bytes before anything is written', function () {
    $huge = limHugeTarget(10);
    [$small] = limTargets(1);
    config()->set('laravel-mongo-auto-sync.limits.max_target_document_bytes', LIM_MAX_BSON - 1024);

    expect(fn () => (new WrtSource)->storeWithSync(new Request, limPayload([$small, $huge])))
        ->toThrow(SyncLimitExceededException::class, "Sync limit 'max_target_document_bytes' exceeded: a Tests\\Models\\WrtTarget document would grow to an estimated");
    expect(limCollection('wrt_sources')->countDocuments())->toBe(0);
    $stored = limStoredTargets();
    expect(limCopies($stored[$huge]))->toBe(0)
        ->and(limCopies($stored[$small]))->toBe(0);

    // a small target fits
    (new WrtSource)->storeWithSync(new Request, limPayload([$small]));
    expect(limCopies(limStoredTargets()[$small]))->toBe(1);
});

it('estimates the size of an EmbedsOne target from the value it replaces', function () {
    [$target] = limTargets(1);
    config()->set('laravel-mongo-auto-sync.limits.max_target_document_bytes', 400);

    $source = (new WrtSource)->storeWithSync(new Request, ['name' => 'S', 'targets' => '[]', 'main' => json_encode([['ref_id' => $target, 'name' => 'M']])]);
    expect((string) limStoredTargets()[$target]['main_source']['ref_id'])->toBe((string) $source->id);

    // the copy is replaced, not added: the same write fits again
    WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'S2', 'targets' => '[]', 'main' => json_encode([['ref_id' => $target, 'name' => 'M']])]);
    expect(limStoredTargets()[$target]['main_source']['name'])->toBe('S2');

    config()->set('laravel-mongo-auto-sync.limits.max_target_document_bytes', 50);
    expect(fn () => WrtSource::find($source->id)->updateWithSync(new Request, ['name' => 'S3', 'targets' => '[]', 'main' => json_encode([['ref_id' => $target, 'name' => 'M']])]))
        ->toThrow(SyncLimitExceededException::class);
    expect(limStoredTargets()[$target]['main_source']['name'])->toBe('S2');
});

it('rolls the whole write back with the transaction option when a target exceeds 16 MB', function () {
    $huge = limHugeTarget(10);

    expect(limDriverError(fn () => (new WrtSource)->storeWithSync(new Request, limPayload([$huge]), ['transaction' => true])))
        ->toContain('Resulting document after update is larger than 16777216');
    expect(limCollection('wrt_sources')->countDocuments())->toBe(0)
        ->and(limCopies(limStoredTargets()[$huge]))->toBe(0);
})->skip(fn () => ! limReplicaSet(), 'transactions need a replica set');

it('fails the background job before its first write', function () {
    $targets = limTargets(3);
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    config()->set('laravel-mongo-auto-sync.limits.max_targets_per_write', 2);

    // the sync queue runs the job in the save: the job fails with the limit, no target receives a copy
    $source = new WrtSource;
    $source->name = 'plain';
    $source->targets = array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $targets);
    expect(fn () => $source->save())
        ->toThrow(SyncLimitExceededException::class, "relationship 'targets' of Tests\\Models\\WrtSource would write its copy on 3 target documents (limit 2)");
    foreach (limStoredTargets() as $target) {
        expect(limCopies($target))->toBe(0);
    }
});

it('records a failed job with the limit message on a real queue', function () {
    $targets = limTargets(2);
    [$target] = $targets;
    (new WrtSource)->storeWithSync(new Request, limPayload([$target], 'other'));
    config()->set('queue.default', 'mongodb');
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    config()->set('laravel-mongo-auto-sync.limits.max_embedded_copies', 1);

    $source = new WrtSource;
    $source->name = 'queued';
    $source->targets = array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $targets);
    $source->save();
    runQueueWorker(['--tries' => 1]);

    $failed = DB::connection('mongodb2')->table('failed_jobs')->get()->all();
    expect($failed)->toHaveCount(1)
        ->and((string) $failed[0]->exception)->toContain("Sync limit 'max_embedded_copies' exceeded: 'sources' of a Tests\\Models\\WrtTarget document would hold 2 copies (limit 1).");
    $stored = limStoredTargets();
    expect(limCopies($stored[$targets[0]]))->toBe(1)
        ->and(limCopies($stored[$targets[1]]))->toBe(0);
});

it('rejects an invalid limit configuration', function (mixed $value) {
    config()->set('laravel-mongo-auto-sync.limits.max_relationship_items', $value);

    expect(fn () => (new WrtSource)->storeWithSync(new Request, limPayload([])))
        ->toThrow(InvalidConfigurationException::class, "Invalid 'limits.max_relationship_items' configuration: expected a positive integer or null.");
})->with([0, -1, 'ten', 1.5]);

it('accepts a numeric string limit (environment variables)', function () {
    config()->set('laravel-mongo-auto-sync.limits.max_relationship_items', '1');
    $targets = limTargets(2);

    expect(fn () => (new WrtSource)->storeWithSync(new Request, limPayload($targets)))->toThrow(SyncLimitExceededException::class);
});

/** The message of the driver exception $operation throws. */
function limDriverError(callable $operation): string
{
    try {
        $operation();
    } catch (DriverException $e) {
        return $e->getMessage();
    }

    throw new RuntimeException('no driver exception');
}

function limReplicaSet(): bool
{
    $hello = DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];

    return isset($hello->setName);
}
