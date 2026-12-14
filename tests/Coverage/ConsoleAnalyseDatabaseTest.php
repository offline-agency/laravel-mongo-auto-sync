<?php

use Illuminate\Support\Facades\Artisan;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\MongoAutoSync\Console\AnalyseDatabase;
use Tests\ConsoleFixtures\Analyse\Loose;
use Tests\Models\NatNativeCopy;
use Tests\Models\SubItem;

beforeEach(function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../ConsoleFixtures/Analyse');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\ConsoleFixtures\Analyse');
    Loose::truncate();
});

test('reports classes whose relations cannot be read and skips classes that are not models', function () {
    // a relation configuration that cannot be read is an error (#43); foreign classes are not analysed
    expect(Artisan::call('mongo-sync:analyse'))->toBe(1);

    expect(Artisan::output())
        ->toContain('Analysing Tests\ConsoleFixtures\Analyse\ThrowingRelations...')
        ->toContain('Cannot read the relations of Tests\ConsoleFixtures\Analyse\ThrowingRelations: relations unavailable')
        ->not->toContain('Analysing Tests\ConsoleFixtures\Analyse\NotEloquent...')
        ->not->toContain('Target not found')
        ->not->toContain('Inconsistency');
});

test('a document without a value for an embeds-many relation does not stop the analysis', function () {
    $empty = new Loose;
    $empty->save();
    $missingTarget = '0000000000000000000000aa';
    $dangling = new Loose;
    $dangling->links = [['ref_id' => $missingTarget]];
    $dangling->save();

    // a missing target fails the analysis (#43)
    expect(Artisan::call('mongo-sync:analyse'))->toBe(1);

    $rendered = Artisan::output();
    expect($rendered)
        ->toContain("Target not found: Tests\\Models\\SubItem ID {$missingTarget} referenced by Tests\\ConsoleFixtures\\Analyse\\Loose ID {$dangling->id}")
        ->not->toContain("Loose ID {$empty->id}");
});

test('--deep skips, in the orphan scan, a model whose relations cannot be read', function () {
    expect(Artisan::call('mongo-sync:analyse', ['--deep' => true]))->toBe(1);

    expect(substr_count(Artisan::output(), 'Cannot read the relations of Tests\ConsoleFixtures\Analyse\ThrowingRelations'))->toBe(1);
});

test('the orphan scan of a --model run discovers the other writers without reporting configuration errors', function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../AnalyseFixtures/BadAutoload');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\BadAutoload');
    config()->set('laravel-mongo-auto-sync.other_models', ['nope' => 'not an array', 'user' => ['model_namespace' => 'App']]);
    SubItem::truncate();

    expect(Artisan::call('mongo-sync:analyse', ['--model' => ['Tests\ConsoleFixtures\Analyse\Loose'], '--deep' => true]))->toBe(0);

    expect(Artisan::output())->not->toContain('Invalid configuration')->not->toContain('Skipped other_models');
});

test('normalises stored and built values for the stale comparison', function () {
    $normalise = new ReflectionMethod(AnalyseDatabase::class, 'normalise');
    $oid = new ObjectId('650000000000000000000001');
    $date = new DateTimeImmutable('2026-01-02 03:04:05.678 UTC');
    $model = new NatNativeCopy(['b' => 1, 'a' => 2]);

    expect($normalise->invoke(null, $oid))->toBe(['$oid' => '650000000000000000000001'])
        ->and($normalise->invoke(null, new UTCDateTime($date)))->toBe(['$date' => 1767323045678])
        ->and($normalise->invoke(null, $date))->toBe(['$date' => 1767323045678])
        ->and($normalise->invoke(null, $model))->toBe(['a' => 2, 'b' => 1])
        ->and($normalise->invoke(null, (object) ['y' => 1, 'x' => [$oid]]))->toBe(['x' => [['$oid' => '650000000000000000000001']], 'y' => 1])
        ->and($normalise->invoke(null, 'v'))->toBe('v');
});
