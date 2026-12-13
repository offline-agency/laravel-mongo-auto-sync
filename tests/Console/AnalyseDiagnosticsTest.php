<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;
use MongoDB\Collection;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\Navigation;
use Tests\Models\SubItem;
use Tests\Models\WrtSource;

/*
 * mongo-sync:analyse diagnostics (roadmap F): --deep (stale, duplicate, orphan copies), --dry-run, scope options,
 * --format=json with ids and counts only, exit codes.
 */

const DIAG_SOURCE = 'Tests\Models\WrtSource';

function diagCollection(string $name): Collection
{
    return DB::connection('mongodb')->getCollection($name);
}

/** @return array{0: int, 1: string} */
function diag(array $options = []): array
{
    $code = Artisan::call('mongo-sync:analyse', $options);

    return [$code, Artisan::output()];
}

/** @return array{0: int, 1: array<string, mixed>} */
function diagJson(array $options = []): array
{
    [$code, $output] = diag($options + ['--format' => 'json']);

    return [$code, json_decode($output, true, 512, JSON_THROW_ON_ERROR)];
}

/** @return list<string> */
function diagTargets(int $count): array
{
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $id = new ObjectId;
        diagCollection('wrt_targets')->insertOne(['_id' => $id, 'name' => "T{$i}", 'sources' => []]);
        $ids[] = (string) $id;
    }

    return $ids;
}

/** A source synced on $targets (synchronous path). */
function diagSource(array $targets, string $name = 'S'): WrtSource
{
    return (new WrtSource)->storeWithSync(new Request, [
        'name' => $name,
        'main' => '[]',
        'targets' => json_encode(array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $targets)),
    ]);
}

/** A source that links to $targets without any copy on them (plain save). */
function diagOneSided(array $targets, string $name = 'one-sided'): WrtSource
{
    $source = new WrtSource;
    $source->name = $name;
    $source->targets = array_map(fn (string $id) => ['ref_id' => $id, 'name' => 'T'], $targets);
    $source->save();

    return $source;
}

function diagSnapshot(): string
{
    $typeMap = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

    return serialize([diagCollection('wrt_sources')->find([], $typeMap)->toArray(), diagCollection('wrt_targets')->find([], $typeMap)->toArray()]);
}

function diagSources(string $target): array
{
    return diagCollection('wrt_targets')->findOne(['_id' => new ObjectId($target)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['sources'];
}

beforeEach(function () {
    foreach (['wrt_targets', 'wrt_sources', 'navigation', 'sub_items', 'jobs', 'failed_jobs'] as $collection) {
        diagCollection($collection)->drop();
    }
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
});

it('keeps the default scan unchanged and finds stale copies with --deep', function () {
    [$target] = diagTargets(1);
    $source = diagSource([$target], 'before');
    // the source changes without its targets (a write outside the package)
    diagCollection('wrt_sources')->updateOne(['_id' => new ObjectId($source->id)], ['$set' => ['name' => 'after']]);

    expect(diag(['--model' => [DIAG_SOURCE]])[0])->toBe(0);

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--deep' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain("Stale copy: Tests\\Models\\WrtSource {$source->id} on Tests\\Models\\WrtTarget {$target} differs from its source in: name.")
        ->and($output)->toContain('Analysis finished: 1 anomalies, 0 errors, 0 repair jobs dispatched.');
});

it('reports no anomaly with --deep on copies written by the sync', function () {
    $targets = diagTargets(3);
    diagSource($targets, 'one');
    diagSource([$targets[0]], 'two');
    $navigation = $this->createNavigation();
    $this->createSubItems(['navigation' => $this->getMiniNavigation($navigation->id)]);

    // CtxNavigation (another writer of SubItem::navigation) is read by the orphan scan: its connection must exist
    config()->set('database.connections.ctx_targets', config('database.connections.mongodb'));

    [$code, $output] = diag(['--model' => [DIAG_SOURCE, Navigation::class, SubItem::class], '--deep' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Analysis finished: 0 anomalies, 0 errors, 0 repair jobs dispatched.')
        ->and($output)->toContain('Scanning Tests\Models\WrtTarget::sources for orphan copies...');
});

it('finds duplicate copies and repairs them with --fix', function () {
    [$target] = diagTargets(1);
    $source = diagSource([$target]);
    $copy = diagSources($target)[0];
    diagCollection('wrt_targets')->updateOne(['_id' => new ObjectId($target)], ['$push' => ['sources' => $copy]]);

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--deep' => true, '--fix' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain("Duplicate copies: 2 copies of Tests\\Models\\WrtSource {$source->id} on Tests\\Models\\WrtTarget {$target}.")
        ->and($output)->toContain("Repair job dispatched for Tests\\Models\\WrtSource {$source->id} (targets).");

    // the sync queue ran the job: one copy left, a new scan is clean
    expect(diagSources($target))->toHaveCount(1)
        ->and(diag(['--model' => [DIAG_SOURCE], '--deep' => true])[0])->toBe(0);
});

it('finds orphan copies and removes them only with --remove-orphans', function () {
    [$kept, $other] = diagTargets(2);
    $source = diagSource([$kept, $other]);
    $ghost = (string) new ObjectId;
    // a copy of a source that does not exist, and a copy on a target the source no longer links to
    diagCollection('wrt_targets')->updateOne(['_id' => new ObjectId($kept)], ['$push' => ['sources' => ['ref_id' => new ObjectId($ghost), 'name' => 'ghost']]]);
    diagCollection('wrt_sources')->updateOne(['_id' => new ObjectId($source->id)], ['$pull' => ['targets' => ['ref_id' => $other]]]);

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--deep' => true, '--fix' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain("Orphan copy: Tests\\Models\\WrtTarget {$kept} holds in 'sources' a copy of Tests\\Models\\WrtSource {$ghost}, which does not exist.")
        ->and($output)->toContain("Orphan copy: Tests\\Models\\WrtTarget {$other} holds in 'sources' a copy of Tests\\Models\\WrtSource {$source->id}, which does not link to it.")
        ->and($output)->toContain('2 anomalies, 0 errors, 0 repair jobs dispatched.');
    expect(diagSources($kept))->toHaveCount(2)->and(diagSources($other))->toHaveCount(1);

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--deep' => true, '--fix' => true, '--remove-orphans' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain("Repair job dispatched that removes the copy of Tests\\Models\\WrtSource {$ghost} (targets) from Tests\\Models\\WrtTarget {$kept}.")
        ->and($output)->toContain('2 anomalies, 0 errors, 2 repair jobs dispatched.');
    expect(array_map(fn ($copy) => (string) $copy['ref_id'], diagSources($kept)))->toBe([(string) $source->id])
        ->and(diagSources($other))->toBe([]);
    expect(diag(['--model' => [DIAG_SOURCE], '--deep' => true])[0])->toBe(0);
});

it('writes and dispatches nothing with --dry-run and states the planned repairs', function () {
    [$missing, $orphaned] = diagTargets(2);
    $source = diagOneSided([$missing]);
    diagCollection('wrt_targets')->updateOne(['_id' => new ObjectId($orphaned)], ['$push' => ['sources' => ['ref_id' => 'ghost', 'name' => 'g']]]);
    $before = diagSnapshot();
    Queue::fake();

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--deep' => true, '--fix' => true, '--remove-orphans' => true, '--dry-run' => true]);

    Queue::assertNothingPushed();
    expect(diagSnapshot())->toBe($before)
        ->and($code)->toBe(1)
        ->and($output)->toContain("Would dispatch a repair job that rewrites the copy of Tests\\Models\\WrtSource {$source->id} (targets) on Tests\\Models\\WrtTarget {$missing}.")
        ->and($output)->toContain("Would dispatch a repair job that removes the copy of Tests\\Models\\WrtSource ghost (targets) from Tests\\Models\\WrtTarget {$orphaned}.")
        ->and($output)->toContain('Analysis finished: 2 anomalies, 0 errors, 2 repair jobs planned (dry run: nothing dispatched).');
});

it('keeps --fix dispatching the repair of missing back references', function () {
    [$target] = diagTargets(1);
    $source = diagOneSided([$target]);
    Queue::fake();

    expect(diag(['--model' => [DIAG_SOURCE], '--fix' => true])[0])->toBe(1);

    Queue::assertPushed(SyncTargetJob::class, fn (SyncTargetJob $job) => $job->sourceId === (string) $source->id && $job->currentTargetIds === [$target] && $job->removedTargetIds === []);
});

it('limits the scan to --model and --ids', function () {
    $targets = diagTargets(2);
    $first = diagOneSided([$targets[0]], 'first');
    $second = diagOneSided([$targets[1]], 'second');

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--ids' => (string) $first->id]);

    expect($code)->toBe(1)
        ->and($output)->toContain((string) $first->id)
        ->and($output)->not->toContain((string) $second->id)
        ->and($output)->not->toContain('Analysing Tests\Models\WrtTarget...')
        ->and($output)->toContain('Analysis finished: 1 anomalies');

    // the orphan scan of --ids looks only at the copies of those ids
    diagCollection('wrt_targets')->updateOne(['_id' => new ObjectId($targets[0])], ['$push' => ['sources' => ['ref_id' => 'ghost', 'name' => 'g']]]);
    [, $json] = diagJson(['--model' => [DIAG_SOURCE], '--ids' => (string) $second->id.', 12', '--deep' => true]);
    expect(array_column($json['findings'], 'type'))->toBe(['missing_copy'])
        ->and($json['options']['ids'])->toBe(3); // "12" names the string and the integer
});

it('stops at --limit and reports an incomplete scan', function () {
    $targets = diagTargets(3);
    foreach ($targets as $target) {
        diagSource([$target]);
    }

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--limit' => '2']);
    expect($code)->toBe(3)
        ->and($output)->toContain('Scan incomplete: --limit=2 reached before the end of a collection.');

    [$code, $json] = diagJson(['--model' => [DIAG_SOURCE], '--limit' => '2', '--deep' => true]);
    expect($code)->toBe(3)
        ->and($json['status'])->toBe('incomplete')
        ->and($json['complete'])->toBeFalse()
        // two relations of 2 sources each, and 2 targets per scanned target list (sources, main_source)
        ->and($json['counts']['sources'])->toBe(4)
        ->and($json['counts']['targets'])->toBe(4);

    expect(diag(['--model' => [DIAG_SOURCE], '--limit' => '3'])[0])->toBe(0);

    // anomalies take precedence over an incomplete scan
    diagOneSided([$targets[0]]);
    expect(diag(['--model' => [DIAG_SOURCE], '--limit' => '10'])[0])->toBe(1);
});

it('rejects an invalid scope or option with exit code 2 before reading anything', function (array $options, string $message) {
    $connection = DB::connection('mongodb');
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    [$code, $output] = diag($options);
    $connection->disableQueryLog();

    expect($code)->toBe(2)
        ->and($output)->toContain($message)
        ->and($connection->getQueryLog())->toBe([]);

    [$code, $json] = diagJson($options);
    expect($code)->toBe(2)
        ->and($json['status'])->toBe('invalid')
        ->and($json['errors'][0]['message'])->toBe($message);
})->with([
    'unknown model' => [['--model' => ['Tests\Models\Nope']], 'Invalid --model: Tests\Models\Nope is not a concrete MDModel class.'],
    'not a model' => [['--model' => [stdClass::class]], 'Invalid --model: stdClass is not a concrete MDModel class.'],
    'ids without model' => [['--ids' => 'abc'], '--ids needs --model: ids are read from the given model classes.'],
    'empty ids' => [['--model' => [DIAG_SOURCE], '--ids' => ' , '], 'Invalid --ids: expected a comma-separated list of ids.'],
    'zero limit' => [['--limit' => '0'], 'Invalid --limit: expected a positive integer.'],
    'text limit' => [['--limit' => 'ten'], 'Invalid --limit: expected a positive integer.'],
    'orphans without deep' => [['--remove-orphans' => true], '--remove-orphans needs --deep (orphan copies are found by the deep scan).'],
]);

it('reports an error when another writer of a target list cannot be read', function () {
    $navigation = $this->createNavigation();
    $this->createSubItems(['navigation' => $this->getMiniNavigation($navigation->id)]);

    [$code, $output] = diag(['--model' => [Navigation::class], '--deep' => true]);

    // CtxNavigation also writes SubItem::navigation, on a connection that is not configured: its copies cannot be
    // told apart from orphans, so the scan of that list fails instead of reporting them
    expect($code)->toBe(1)
        ->and($output)->toContain('Orphan scan of Tests\Models\SubItem::navigation failed: Database connection [ctx_targets] not configured.')
        ->and($output)->not->toContain('Orphan copy');
});

it('rejects an unknown format', function () {
    [$code, $output] = diag(['--format' => 'xml']);

    expect($code)->toBe(2)->and($output)->toContain('Invalid --format: expected text or json.');
});

it('prints one JSON document with ids, counts and names only', function () {
    [$target, $missing] = diagTargets(2);
    $source = diagSource([$target], 'Secret Name');
    diagCollection('wrt_sources')->updateOne(['_id' => new ObjectId($source->id)], ['$set' => ['name' => 'Another Secret'], '$push' => ['targets' => ['ref_id' => $missing, 'name' => 'Hidden']]]);
    Queue::fake();

    [$code, $output] = diag(['--model' => [DIAG_SOURCE], '--deep' => true, '--fix' => true, '--format' => 'json']);
    $json = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

    expect($code)->toBe(1)
        ->and($output)->not->toContain('Secret')->not->toContain('Hidden')->not->toContain('Analysing')
        ->and($json['status'])->toBe('anomalies')
        ->and($json['exit_code'])->toBe(1)
        ->and($json['complete'])->toBeTrue()
        ->and($json['counts'])->toMatchArray(['sources' => 2, 'references' => 2, 'anomalies' => 2, 'errors' => 0, 'repairs_planned' => 1, 'repairs_dispatched' => 1, 'findings' => ['missing_copy' => 1, 'stale' => 1]])
        ->and($json['findings'])->toBe([
            ['type' => 'stale', 'source_model' => DIAG_SOURCE, 'relation' => 'targets', 'source_id' => (string) $source->id, 'target_model' => 'Tests\Models\WrtTarget', 'target_id' => $target, 'fields' => ['name']],
            ['type' => 'missing_copy', 'source_model' => DIAG_SOURCE, 'relation' => 'targets', 'source_id' => (string) $source->id, 'target_model' => 'Tests\Models\WrtTarget', 'target_id' => $missing],
        ])
        ->and($json['repairs'])->toBe([
            ['action' => 'sync', 'source_model' => DIAG_SOURCE, 'source_id' => (string) $source->id, 'relation' => 'targets', 'target_model' => 'Tests\Models\WrtTarget', 'target_ids' => [$target, $missing], 'dispatched' => true],
        ]);
});

it('reports errors in JSON by type and exception class, without the exception message', function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../AnalyseFixtures/Operational');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\Operational');
    config()->set('laravel-mongo-auto-sync.other_models', []);

    [$code, $json] = diagJson();

    expect($code)->toBe(1)
        ->and($json['status'])->toBe('error')
        ->and($json['errors'])->toBe([['type' => 'analysis', 'model' => 'Tests\AnalyseFixtures\Operational\BrokenConnection', 'relation' => 'links', 'exception' => InvalidArgumentException::class]]);
});

it('exits 0 on a clean JSON scan', function () {
    [$code, $json] = diagJson(['--model' => [DIAG_SOURCE]]);

    expect($code)->toBe(0)->and($json['status'])->toBe('clean')->and($json['findings'])->toBe([]);
});

it('scans the targets for orphans in pages', function () {
    $targets = diagTargets(101);
    diagSource($targets);

    [$code, $json] = diagJson(['--model' => [DIAG_SOURCE], '--deep' => true]);

    expect($code)->toBe(0)->and($json['counts']['targets'])->toBe(202);
});
