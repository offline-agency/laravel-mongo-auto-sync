<?php

use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\Navigation;
use Tests\Models\SubItem;

/*
 * mongo-sync:analyse --fix: once a repair is dispatched for an EmbedsOne inverse, a later source of the same run
 * that links to the same target is a conflict, whether the repair job already ran (sync queue, an active worker on
 * an asynchronous queue) or not (the job is still queued): two repairs would overwrite each other.
 */

beforeEach(function () {
    foreach (['navigation', 'sub_items', 'jobs', 'failed_jobs'] as $collection) {
        DB::table($collection)->truncate();
    }
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../AnalyseFixtures/Healthy');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\Healthy');
    config()->set('laravel-mongo-auto-sync.other_models', []);
});

function anaClaimNavigation(SubItem $subItem, string $text): Navigation
{
    $navigation = new Navigation;
    $navigation->text = $text;
    $navigation->sub_items = [['ref_id' => (string) $subItem->id, 'code' => 'c']];
    $navigation->save();

    return $navigation;
}

/** @return list<string> */
function anaClaimExpected(Navigation $first, Navigation $second, SubItem $subItem): array
{
    return [
        "Inconsistency: Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} links to Tests\\Models\\SubItem {$subItem->id}, but target missing back reference.",
        "Conflict: Tests\\AnalyseFixtures\\Healthy\\Navigation {$second->id} links to Tests\\Models\\SubItem {$subItem->id}, which embeds Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} instead; not repaired.",
    ];
}

/** @return list<string> */
function anaClaimAnomalies(string $output): array
{
    return array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line) => preg_match('/^(Target not found|Inconsistency|Conflict):/', $line) === 1));
}

test('an active worker of an asynchronous queue runs the first repair before the second source is analysed', function () {
    config()->set('queue.default', 'mongodb');
    config()->set('laravel-mongo-auto-sync.queue_name', 'analyse_worker');
    // a worker that takes every job as soon as it is queued
    Event::listen(JobQueued::class, function () {
        app('queue.worker')->runNextJob('mongodb', 'analyse_worker', new WorkerOptions(sleep: 0, maxTries: 1));
    });
    $subItem = $this->createSubItems();
    $first = anaClaimNavigation($subItem, 'first');
    $second = anaClaimNavigation($subItem, 'second');

    $code = Artisan::call('mongo-sync:analyse', ['--fix' => true]);
    $output = Artisan::output();

    expect($code)->toBe(1);
    expect(anaClaimAnomalies($output))->toBe(anaClaimExpected($first, $second, $subItem));
    expect($output)->toContain('2 anomalies, 0 errors, 1 repair jobs dispatched.');
    expect((string) SubItem::find($subItem->id)->navigation->ref_id)->toBe((string) $first->id);
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('a repair still queued claims its EmbedsOne target for the rest of the run', function () {
    $subItem = $this->createSubItems();
    $first = anaClaimNavigation($subItem, 'first');
    $second = anaClaimNavigation($subItem, 'second');
    Queue::fake();

    $code = Artisan::call('mongo-sync:analyse', ['--fix' => true]);
    $output = Artisan::output();

    expect($code)->toBe(1);
    expect(anaClaimAnomalies($output))->toBe(anaClaimExpected($first, $second, $subItem));
    Queue::assertPushed(SyncTargetJob::class, 1);
    Queue::assertPushed(SyncTargetJob::class, fn (SyncTargetJob $job) => $job->sourceId === (string) $first->id);
});

test('without --fix nothing is claimed: both sources are inconsistencies', function () {
    $subItem = $this->createSubItems();
    anaClaimNavigation($subItem, 'first');
    anaClaimNavigation($subItem, 'second');

    Artisan::call('mongo-sync:analyse');

    expect(Artisan::output())->toContain('2 anomalies, 0 errors, 0 repair jobs dispatched.')->not->toContain('Conflict');
});

test('a repair that cannot be dispatched claims nothing', function () {
    config()->set('laravel-mongo-auto-sync.queue_connection', 'missing-connection');
    $subItem = $this->createSubItems();
    anaClaimNavigation($subItem, 'first');
    anaClaimNavigation($subItem, 'second');

    Artisan::call('mongo-sync:analyse', ['--fix' => true]);

    expect(Artisan::output())->toContain('2 anomalies, 2 errors, 0 repair jobs dispatched.')->not->toContain('Conflict');
});

test('an EmbedsMany inverse is not claimed: every source missing from it is repaired', function () {
    $navigation = new Navigation;
    $navigation->text = 'shared';
    $navigation->save();
    $subItems = DB::connection('mongodb')->getCollection('sub_items');
    $first = $subItems->insertOne(['code' => 'a', 'navigation' => ['ref_id' => (string) $navigation->id]])->getInsertedId();
    $second = $subItems->insertOne(['code' => 'b', 'navigation' => ['ref_id' => (string) $navigation->id]])->getInsertedId();
    Queue::fake();

    Artisan::call('mongo-sync:analyse', ['--fix' => true]);

    expect(Artisan::output())->toContain('2 anomalies, 0 errors, 2 repair jobs dispatched.')->not->toContain('Conflict');
    expect(Queue::pushed(SyncTargetJob::class)->map(fn (SyncTargetJob $job) => $job->sourceId)->all())
        ->toBe([(string) $first, (string) $second]);
});

/** @return array<mixed> the claims the last mongo-sync:analyse run recorded */
function anaClaims(): array
{
    $command = Artisan::all()['mongo-sync:analyse'];

    return (new ReflectionProperty($command, 'claimed'))->getValue($command);
}

test('repairs of an EmbedsMany inverse record no claim, those of an EmbedsOne inverse one per target', function () {
    config()->set('laravel-mongo-auto-sync.other_models', ['anaSource' => ['model_namespace' => 'Tests\Models']]);
    DB::table('ana_sources')->truncate();
    DB::table('ana_targets')->truncate();
    $sources = DB::connection('mongodb')->getCollection('ana_sources');
    $targets = DB::connection('mongodb')->getCollection('ana_targets');
    for ($s = 0; $s < 3; $s++) {
        $refs = [];
        for ($t = 0; $t < 4; $t++) {
            $refs[] = ['ref_id' => (string) $targets->insertOne(['sources' => []])->getInsertedId()];
        }
        $sources->insertOne(['targets' => $refs]);
    }
    $subItem = $this->createSubItems();
    $first = anaClaimNavigation($subItem, 'first');
    Queue::fake();

    Artisan::call('mongo-sync:analyse', ['--fix' => true]);

    expect(Artisan::output())->toContain('13 anomalies, 0 errors, 4 repair jobs dispatched.');
    // 12 EmbedsMany repairs: nothing kept for them; the EmbedsOne repair claims its target for the first source
    // (collection 1: navigation, after sub_items)
    expect(anaClaims())->toBe(['Tests\Models\SubItem|navigation' => ['oid:'.$subItem->id => '1|string:'.$first->id]]);
});

test('sources of two collections that share an _id are two sources of an EmbedsOne target', function () {
    config()->set('laravel-mongo-auto-sync.other_models', ['anaNavigationCopy' => ['model_namespace' => 'Tests\Models']]);
    DB::table('ana_navigation_copy')->truncate();
    $subItem = $this->createSubItems();
    $first = anaClaimNavigation($subItem, 'first');
    DB::connection('mongodb')->getCollection('ana_navigation_copy')->insertOne([
        '_id' => new ObjectId((string) $first->id),
        'text' => 'copy',
        'sub_items' => [['ref_id' => (string) $subItem->id, 'code' => 'c']],
    ]);
    Queue::fake();

    Artisan::call('mongo-sync:analyse', ['--fix' => true]);
    $output = Artisan::output();

    expect(anaClaimAnomalies($output))->toBe([
        "Inconsistency: Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} links to Tests\\Models\\SubItem {$subItem->id}, but target missing back reference.",
        "Conflict: Tests\\Models\\AnaNavigationCopy {$first->id} links to Tests\\Models\\SubItem {$subItem->id}, which embeds Tests\\AnalyseFixtures\\Healthy\\Navigation {$first->id} instead; not repaired.",
    ]);
    Queue::assertPushed(SyncTargetJob::class, 1);
    Queue::assertPushed(SyncTargetJob::class, fn (SyncTargetJob $job) => $job->sourceClass === 'Tests\AnalyseFixtures\Healthy\Navigation');
});
