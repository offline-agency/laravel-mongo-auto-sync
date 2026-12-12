<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\AnaTarget;
use Tests\Models\Navigation;
use Tests\Models\SubItem;

/*
 * mongo-sync:analyse reads the targets of a page of sources with a few batched queries instead of one query per
 * reference, and falls back to the per-reference read when a batch would not be equivalent.
 */

beforeEach(function () {
    foreach (['ana_sources', 'ana_targets', 'navigation', 'sub_items', 'jobs', 'failed_jobs'] as $collection) {
        DB::table($collection)->truncate();
    }
    AnaTarget::$scope = null;
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../AnalyseFixtures/Healthy');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\Healthy');
    config()->set('laravel-mongo-auto-sync.other_models', ['anaSource' => ['model_namespace' => 'Tests\Models']]);
});

afterEach(function () {
    AnaTarget::$scope = null;
});

/** @return array{0: int, 1: string, 2: int} exit code, output and the number of finds on $collection with an _id filter */
function anaAnalyse(array $options = [], string $collection = 'ana_targets'): array
{
    $connection = DB::connection('mongodb');
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    try {
        $code = Artisan::call('mongo-sync:analyse', $options);
    } finally {
        $log = $connection->getQueryLog();
        $connection->disableQueryLog();
    }
    $finds = count(array_filter($log, fn (array $entry) => str_starts_with($entry['query'], '{ "find" : "'.$collection.'"')
        && str_contains($entry['query'], '"_id" : { "$in"')));

    return [$code, Artisan::output(), $finds];
}

/** @return list<string> the anomaly lines of an output, in order */
function anaAnomalies(string $output): array
{
    return array_values(array_filter(
        array_map('trim', explode("\n", $output)),
        fn (string $line) => preg_match('/^(Target not found|Inconsistency|Conflict):/', $line) === 1,
    ));
}

function anaSource(int|string|ObjectId $id, array $refs): void
{
    DB::connection('mongodb')->getCollection('ana_sources')->insertOne([
        '_id' => $id,
        'targets' => array_map(fn ($ref) => ['ref_id' => $ref], $refs),
    ]);
}

function anaTarget(mixed $id, array $sources, array $fields = []): void
{
    DB::connection('mongodb')->getCollection('ana_targets')->insertOne([
        '_id' => $id,
        'sources' => array_map(fn ($ref) => ['ref_id' => $ref], $sources),
        ...$fields,
    ]);
}

/** A neutral option that the batch does not know: it forces the per-reference read without changing any result. */
function anaForcePerReference(): void
{
    AnaTarget::$scope = fn (Builder $query) => $query->getQuery()->options(['showRecordId' => false]);
}

test('the batched read reports what the per-reference read reports, with mixed id types and twins', function () {
    $s1 = new ObjectId;
    $s1Hex = (string) $s1;
    $o1 = new ObjectId;
    $s2 = (string) new ObjectId;
    $o5 = new ObjectId;
    $missingHex = strtoupper($s2);

    anaTarget($o1, [$s1Hex]);
    anaTarget($s2, []);
    anaTarget(7, ['42']);
    anaTarget('8', [$s1Hex]);
    anaTarget($o5, [$s1Hex]);           // twins: the per-reference first() returns the string one (index order)
    anaTarget((string) $o5, []);
    anaTarget(6.0, [$s1Hex]);           // a double _id matches the integer reference 6
    anaTarget(new Decimal128('10'), [$s1Hex]);
    anaSource($s1, [$o1, $s2, 7, '8', (string) $o5, strtoupper((string) $o1), $missingHex, 9, '7', 8, 6, 10]);
    anaSource(42, [7, $o1]);

    $expected = [
        "Inconsistency: Tests\\Models\\AnaSource {$s1Hex} links to Tests\\Models\\AnaTarget {$s2}, but target missing back reference.",
        "Inconsistency: Tests\\Models\\AnaSource {$s1Hex} links to Tests\\Models\\AnaTarget 7, but target missing back reference.",
        "Inconsistency: Tests\\Models\\AnaSource {$s1Hex} links to Tests\\Models\\AnaTarget {$o5}, but target missing back reference.",
        "Target not found: Tests\\Models\\AnaTarget ID {$missingHex} referenced by Tests\\Models\\AnaSource ID {$s1Hex}",
        "Target not found: Tests\\Models\\AnaTarget ID 9 referenced by Tests\\Models\\AnaSource ID {$s1Hex}",
        "Target not found: Tests\\Models\\AnaTarget ID 7 referenced by Tests\\Models\\AnaSource ID {$s1Hex}",
        "Target not found: Tests\\Models\\AnaTarget ID 8 referenced by Tests\\Models\\AnaSource ID {$s1Hex}",
        'Inconsistency: Tests\\Models\\AnaSource 42 links to Tests\\Models\\AnaTarget 7, but target missing back reference.',
        "Inconsistency: Tests\\Models\\AnaSource 42 links to Tests\\Models\\AnaTarget {$o1}, but target missing back reference.",
    ];

    [$batchedCode, $batched, $batchedFinds] = anaAnalyse();
    anaForcePerReference();
    [$perReferenceCode, $perReference, $perReferenceFinds] = anaAnalyse();

    expect(anaAnomalies($batched))->toBe($expected);
    expect(anaAnomalies($perReference))->toBe($expected);
    expect($batchedCode)->toBe(1)->and($perReferenceCode)->toBe(1);
    expect($perReferenceFinds)->toBe(14);
    // one batched query, plus per-reference reads for the twins and, because the chunk returned an _id the batch
    // cannot index (Decimal128), for the 5 references the batch did not match
    expect($batchedFinds)->toBe(1 + 1 + 5);
});

test('targets are read with one query per chunk of ids, not one per reference', function () {
    // 60 sources x 20 references: two pages (1000 + 200 references), chunks of 250 ids
    $targets = [];
    $sources = [];
    for ($s = 0; $s < 60; $s++) {
        $sourceId = new ObjectId;
        $refs = [];
        for ($t = 0; $t < 20; $t++) {
            $id = new ObjectId;
            // ObjectId and hexadecimal string targets, referenced by their hexadecimal string
            $targets[] = ['_id' => ($t % 2 === 0) ? $id : (string) $id, 'sources' => [['ref_id' => (string) $sourceId]]];
            $refs[] = ['ref_id' => (string) $id];
        }
        $sources[] = ['_id' => $sourceId, 'targets' => $refs];
    }
    DB::connection('mongodb')->getCollection('ana_targets')->insertMany($targets);
    DB::connection('mongodb')->getCollection('ana_sources')->insertMany($sources);

    [$code, $output, $finds] = anaAnalyse();

    expect($output)->toContain('Analysis finished: 0 anomalies, 0 errors, 0 repair jobs dispatched.');
    expect($code)->toBe(0);
    expect($finds)->toBe(4 + 1)
        ->toBeLessThanOrEqual((int) ceil(1200 / 250) + 2);
});

test('a chunk of ids is also bounded by its size in bytes', function () {
    $refs = array_map(fn (int $i) => str_repeat((string) $i, 150_000), range(1, 8));
    anaSource(new ObjectId, $refs);

    [$code, $output, $finds] = anaAnalyse();

    expect($code)->toBe(1);
    expect(substr_count($output, 'Target not found: Tests\Models\AnaTarget ID'))->toBe(8);
    // 3 + 3 + 2 references of 150 kB under the 512 kB budget of a chunk
    expect($finds)->toBe(3);
});

test('--fix dispatches the same jobs as the per-reference read', function () {
    $sources = [new ObjectId, 7, (string) new ObjectId];
    foreach ($sources as $i => $source) {
        $consistent = new ObjectId;
        anaTarget($consistent, [is_int($source) ? $source : (string) $source]);
        $missingA = new ObjectId;
        $missingB = (string) new ObjectId;
        anaTarget($missingA, []);
        anaTarget($missingB, []);
        anaSource($source, [$missingA, $consistent, $missingB]);
        $expected[] = [is_int($source) ? $source : (string) $source, [(string) $missingA, $missingB]];
    }
    $jobs = function (): array {
        Queue::fake();
        [$code, $output] = anaAnalyse(['--fix' => true]);
        expect($code)->toBe(1)->and($output)->toContain('6 anomalies, 0 errors, 3 repair jobs dispatched.');
        Queue::assertPushed(SyncTargetJob::class, 3);

        return Queue::pushed(SyncTargetJob::class)->map(fn (SyncTargetJob $job) => [$job->sourceId, $job->currentTargetIds])->all();
    };

    $batched = $jobs();
    anaForcePerReference();
    $perReference = $jobs();

    expect($batched)->toBe($expected)->and($perReference)->toBe($expected);
});

test('target queries that a batch would change are read one reference at a time', function (Closure $scope, string $reason, string $dataset, int $exitCode, int $notFound) {
    $dataset();
    AnaTarget::$scope = $scope;

    [$code, $output, $finds] = anaAnalyse();

    expect($output)->toContain("Per-reference reads for Tests\\Models\\AnaTarget: {$reason}.");
    expect(substr_count($output, 'Target not found'))->toBe($notFound);
    expect($code)->toBe($exitCode);
    expect($finds)->toBe(3);
})->with([
    'limit' => [fn (Builder $q) => $q->limit(1), 'its query uses limit', 'anaShapeDataset', 0, 0],
    // a skip hides the only match of each reference: per reference, every target is missing
    'skip' => [fn (Builder $q) => $q->skip(1), 'its query uses skip', 'anaShapeDataset', 1, 3],
    'sort between twins' => [fn (Builder $q) => $q->orderBy('rank', 'desc'), 'its query uses sort', 'anaTwinsDataset', 0, 0],
    'case-insensitive collation' => [fn (Builder $q) => $q->getQuery()->options(['collation' => ['locale' => 'en', 'strength' => 2]]), 'its query uses collation', 'anaCollationDataset', 0, 0],
    'projection without _id' => [fn (Builder $q) => $q->getQuery()->project(['_id' => 0]), 'its query uses projection', 'anaShapeDataset', 0, 0],
    'let and $expr' => [fn (Builder $q) => $q->getQuery()->options(['let' => ['k' => 'a']])->whereRaw(['$expr' => ['$eq' => ['$kind', '$$k']]]), 'its query uses let', 'anaShapeDataset', 0, 0],
    '$expr' => [fn (Builder $q) => $q->whereRaw(['$expr' => ['$eq' => ['$kind', 'a']]]), 'its filter uses $expr', 'anaShapeDataset', 0, 0],
    'after-query callback' => [fn (Builder $q) => $q->afterQuery(fn ($models) => $models->take(1)), 'its query has after-query callbacks', 'anaShapeDataset', 0, 0],
]);

/** One source and three targets that embed it back. */
function anaShapeDataset(): void
{
    $source = new ObjectId;
    $refs = [];
    foreach (['a', 'a', 'a'] as $kind) {
        $refs[] = $id = new ObjectId;
        anaTarget($id, [(string) $source], ['kind' => $kind, 'rank' => 1]);
    }
    anaSource($source, $refs);
}

/** Three references to ObjectId/string twins: only the ObjectId twin, ranked first by the scope, embeds the source back. */
function anaTwinsDataset(): void
{
    $source = new ObjectId;
    $refs = [];
    for ($i = 0; $i < 3; $i++) {
        $refs[] = $id = new ObjectId;
        anaTarget($id, [(string) $source], ['rank' => 2]);
        anaTarget((string) $id, [], ['rank' => 1]);
    }
    anaSource($source, $refs);
}

/** Three references that match their target only with a case-insensitive collation. */
function anaCollationDataset(): void
{
    $source = new ObjectId;
    foreach (['alpha', 'beta', 'gamma'] as $key) {
        anaTarget($key, [(string) $source]);
    }
    anaSource($source, ['ALPHA', 'Beta', 'gAmma']);
}

test('a target query compiled to an aggregation is read one reference at a time', function () {
    anaShapeDataset();
    AnaTarget::$scope = fn (Builder $q) => $q->groupBy('kind');

    [, $output] = anaAnalyse();

    expect($output)->toContain('Per-reference reads for Tests\Models\AnaTarget: its query compiles to aggregate.');
});

test('a global scope that only filters keeps the batched read', function () {
    anaShapeDataset();
    AnaTarget::$scope = fn (Builder $q) => $q->where('kind', 'a')->getQuery()->hint(['_id' => 1]);

    [$code, $output, $finds] = anaAnalyse();

    expect($output)->not->toContain('Per-reference reads');
    expect($code)->toBe(0);
    expect($finds)->toBe(1);
});

test('two sources repaired through the sync queue do not overwrite the EmbedsOne inverse of their target', function () {
    config()->set('queue.default', 'sync');
    $subItem = $this->createSubItems();
    $first = anaNavigation($subItem, 'first');
    $second = anaNavigation($subItem, 'second');

    [$code, $output] = anaAnalyse(['--fix' => true]);

    expect($code)->toBe(1);
    expect(anaAnomalies($output))->toBe([
        "Inconsistency: Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} links to Tests\\Models\\SubItem {$subItem->id}, but target missing back reference.",
        "Conflict: Tests\\AnalyseFixtures\\Healthy\\Navigation {$second->id} links to Tests\\Models\\SubItem {$subItem->id}, which embeds Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} instead; not repaired.",
    ]);
    expect($output)->toContain('1 repair jobs dispatched');
    expect((string) SubItem::find($subItem->id)->navigation->ref_id)->toBe((string) $first->id);
});

test('with a deferred queue the second source is a conflict, decided from one batched read', function () {
    $subItem = $this->createSubItems();
    $first = anaNavigation($subItem, 'first');
    $second = anaNavigation($subItem, 'second');
    Queue::fake();

    [$code, $output, $finds] = anaAnalyse(['--fix' => true], 'sub_items');

    expect($code)->toBe(1);
    // the queued repair of the first source claims the EmbedsOne inverse: repairing the second would overwrite it
    expect($output)->toContain('2 anomalies, 0 errors, 1 repair jobs dispatched.')
        ->toContain("Conflict: Tests\\AnalyseFixtures\\Healthy\\Navigation {$second->id} links to Tests\\Models\\SubItem {$subItem->id}, which embeds Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} instead; not repaired.");
    Queue::assertPushed(SyncTargetJob::class, 1);
    expect(Queue::pushed(SyncTargetJob::class)->map(fn (SyncTargetJob $job) => $job->sourceId)->all())
        ->toBe([(string) $first->id]);
    expect($finds)->toBe(1);
});

function anaNavigation(SubItem $subItem, string $text): Navigation
{
    $navigation = new Navigation;
    $navigation->text = $text;
    $navigation->sub_items = [['ref_id' => (string) $subItem->id, 'code' => 'c']];
    $navigation->save();

    return $navigation;
}
