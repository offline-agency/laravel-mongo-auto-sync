<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\NestedTargetBudgetExceededException;
use OfflineAgency\MongoAutoSync\Nested\NestedTargets;
use OfflineAgency\MongoAutoSync\Nested\NestedTargetSyncJob;
use Tests\NestedFixtures\NtsArticle;
use Tests\NestedFixtures\NtsCategory;

/*
 * F10 (experimental): declared nested targets. The copy of a source kept inside the embedded documents of a target
 * (sections.articles, meta.pick, ...) is refreshed in place and removed with the source, besides the copy at
 * methodOnTarget. Before 4.2 only methodOnTarget was written: the nested copies stayed stale.
 */

const NTS_TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

/**
 * @return array<string, mixed>
 */
function ntsCategory(string $id): array
{
    return (array) DB::connection('mongodb')->getCollection('nts_categories')->findOne(['_id' => new ObjectId($id)], NTS_TYPEMAP);
}

/**
 * The raw article document.
 *
 * @return array<string, mixed>|null
 */
function ntsArticleDoc(string $id): ?array
{
    $doc = DB::connection('mongodb')->getCollection('nts_articles')->findOne(['_id' => new ObjectId($id)], NTS_TYPEMAP);

    return $doc === null ? null : (array) $doc;
}

/**
 * @param  array<string, mixed>  $values
 */
function ntsInsertCategory(array $values = []): string
{
    $id = new ObjectId;
    DB::connection('mongodb')->getCollection('nts_categories')->insertOne(['_id' => $id, 'name' => 'C', 'articles' => []] + $values);

    return (string) $id;
}

/**
 * A category holding a copy of $articleId (named $name) at every declared path, next to copies of another source
 * and unrelated fields, so a write that is not positional enough would show.
 *
 * @return array<string, mixed>
 */
function ntsNestedLayout(string $articleId, string $name): array
{
    $mine = ['ref_id' => $articleId, 'name' => $name];
    $other = ['ref_id' => 'other', 'name' => 'Other'];

    return [
        'highlights' => [$other, $mine],
        'sections' => [
            ['title' => 'S0', 'articles' => [$mine, $other, $mine], 'lead' => $mine, 'rows' => [
                ['label' => 'R0', 'articles' => [$other]],
                ['label' => 'R1', 'articles' => [$other, $mine]],
            ]],
            ['title' => 'S1', 'articles' => [$other], 'lead' => $other, 'rows' => []],
            ['title' => 'S2', 'articles' => null],
            ['title' => 'S3'],
        ],
        'meta' => ['note' => 'keep', 'pick' => $mine, 'blocks' => [
            ['kind' => 'a', 'pick' => $other],
            ['kind' => 'b', 'pick' => $mine],
        ]],
    ];
}

function ntsStore(array $categories, array $extra = [], array $options = []): NtsArticle
{
    return (new NtsArticle)->storeWithSync(new Request, $extra + ['name' => 'First', 'main' => '', 'categories' => json_encode(array_map(fn ($id) => ['ref_id' => $id, 'name' => 'C'], $categories))], $options);
}

/**
 * The layout of ntsNestedLayout() with every copy of $articleId removed.
 *
 * @return array<string, mixed>
 */
function ntsLayoutWithout(): array
{
    $other = ['ref_id' => 'other', 'name' => 'Other'];

    return [
        'highlights' => [$other],
        'sections' => [
            ['title' => 'S0', 'articles' => [$other], 'lead' => null, 'rows' => [
                ['label' => 'R0', 'articles' => [$other]],
                ['label' => 'R1', 'articles' => [$other]],
            ]],
            ['title' => 'S1', 'articles' => [$other], 'lead' => $other, 'rows' => []],
            ['title' => 'S2', 'articles' => null],
            ['title' => 'S3'],
        ],
        'meta' => ['note' => 'keep', 'pick' => null, 'blocks' => [
            ['kind' => 'a', 'pick' => $other],
            ['kind' => 'b', 'pick' => null],
        ]],
    ];
}

/**
 * @param  array<string, mixed>  $category
 * @return array<string, mixed>
 */
function ntsNested(array $category): array
{
    $nested = [];
    foreach (['highlights', 'sections', 'meta'] as $key) {
        if (array_key_exists($key, $category)) {
            $nested[$key] = $category[$key];
        }
    }

    return $nested;
}

/**
 * The stored nested copies without the timestamps of the mini models.
 *
 * @return array<string, mixed>
 */
function ntsStrip(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    unset($value['updated_at'], $value['created_at']);

    return array_map(ntsStrip(...), $value);
}

beforeEach(function () {
    foreach (['nts_categories', 'nts_articles', 'jobs'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    NtsArticle::$nestedTargets = NtsArticle::PATHS;
    NtsArticle::$mainNestedTargets = null;
    NtsCategory::$scope = null;
    NtsCategory::$untimed = false;
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    config()->set('laravel-mongo-auto-sync.nested_targets', ['enabled' => true, 'max_depth' => 3, 'max_targets' => 500]);
});

afterEach(function () {
    NtsCategory::$untimed = false;
    NtsArticle::$nestedTargets = NtsArticle::PATHS;
    NtsArticle::$mainNestedTargets = null;
    NtsCategory::$scope = null;
});

dataset('nts paths', [
    'background' => [true],
    'synchronous' => [false],
]);

it('refreshes the copies at 1, 2 and 3 levels in place, keeping order, duplicates and sibling fields', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $categoryId = ntsInsertCategory();
    $article = ntsStore([$categoryId]);
    $id = (string) $article->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'First')]);

    $article->updateWithSync(new Request, ['name' => 'Renamed'], ['request_type' => 'partial']);

    $stored = ntsCategory($categoryId);
    expect(ntsStrip(ntsNested($stored)))->toBe(ntsNestedLayout($id, 'Renamed'))
        ->and(ntsStrip($stored['articles']))->toBe([['ref_id' => $id, 'name' => 'Renamed']])
        ->and($stored['name'])->toBe('C');
})->with('nts paths');

it('leaves nested copies stale when the relationship declares no nested targets (default behaviour)', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    NtsArticle::$nestedTargets = null;
    config()->set('laravel-mongo-auto-sync.nested_targets.enabled', false);
    $categoryId = ntsInsertCategory();
    $article = ntsStore([$categoryId]);
    $id = (string) $article->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'First')]);

    $article->updateWithSync(new Request, ['name' => 'Renamed'], ['request_type' => 'partial']);

    $stored = ntsCategory($categoryId);
    expect(ntsStrip(ntsNested($stored)))->toBe(ntsNestedLayout($id, 'First'))
        ->and(ntsStrip($stored['articles']))->toBe([['ref_id' => $id, 'name' => 'Renamed']]);
})->with('nts paths');

it('does not touch updated_at of a target model without timestamps', function () {
    NtsCategory::$untimed = true;
    $categoryId = ntsInsertCategory();
    $article = ntsStore([$categoryId]);
    $id = (string) $article->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'First')]);

    $article->updateWithSync(new Request, ['name' => 'Untimed'], ['request_type' => 'partial']);

    $stored = ntsCategory($categoryId);
    expect($stored)->not->toHaveKey('updated_at')
        ->and(ntsStrip(ntsNested($stored)))->toBe(ntsNestedLayout($id, 'Untimed'));
});

it('never places a nested copy on create: only methodOnTarget receives one', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $layout = ntsLayoutWithout();
    $categoryId = ntsInsertCategory($layout);

    $id = (string) ntsStore([$categoryId])->getKey();

    $stored = ntsCategory($categoryId);
    expect(ntsNested($stored))->toBe($layout)
        ->and(ntsStrip($stored['articles']))->toBe([['ref_id' => $id, 'name' => 'First']]);
})->with('nts paths');

it('removes the nested copies of a deleted source and keeps the other sources', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $categoryId = ntsInsertCategory();
    $article = ntsStore([$categoryId]);
    $id = (string) $article->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'First')]);

    $article->destroyWithSync();

    $stored = ntsCategory($categoryId);
    expect(ntsNested($stored))->toBe(ntsLayoutWithout())
        ->and($stored['articles'])->toBe([])
        ->and(ntsArticleDoc($id))->toBeNull();
})->with('nts paths');

it('writes the nested copies of the stored state when a newer save lands between the save and the target writes', function () {
    $categoryId = ntsInsertCategory();
    $id = (string) ntsStore([$categoryId])->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'First')]);
    $a = NtsArticle::findOrFail($id);
    $b = NtsArticle::findOrFail($id);
    $fired = false;
    NtsArticle::saved(function (NtsArticle $saved) use (&$fired, $a, $b) {
        if (! $fired && $saved === $a) {
            $fired = true;
            // B saves a newer state between the save of A and the target writes of A
            $b->updateWithSync(new Request, ['name' => 'Newer'], ['request_type' => 'partial']);
        }
    });

    $a->updateWithSync(new Request, ['name' => 'Older'], ['request_type' => 'partial']);

    // A finds its revision overwritten and writes the stored state: the nested copies keep the newer name
    $stored = ntsCategory($categoryId);
    expect($fired)->toBeTrue()
        ->and(ntsStrip(ntsNested($stored)))->toBe(ntsNestedLayout($id, 'Newer'))
        ->and(ntsStrip($stored['articles']))->toBe([['ref_id' => $id, 'name' => 'Newer']]);
});

it('deletes a source that references no target without writing nested copies', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $categoryId = ntsInsertCategory(ntsNestedLayout('someone-else', 'Kept'));
    $article = ntsStore([]);
    $id = (string) $article->getKey();

    $article->destroyWithSync();

    expect(ntsArticleDoc($id))->toBeNull()
        ->and(ntsNested(ntsCategory($categoryId)))->toBe(ntsNestedLayout('someone-else', 'Kept'));
})->with('nts paths');

it('moves: the target the source stops referencing loses its nested copies, the new one is refreshed', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $first = ntsInsertCategory();
    $second = ntsInsertCategory();
    $article = ntsStore([$first]);
    $id = (string) $article->getKey();
    foreach ([$first, $second] as $categoryId) {
        DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'Stale')]);
    }

    $article->updateWithSync(new Request, ['name' => 'Moved', 'categories' => json_encode([['ref_id' => $second, 'name' => 'C']])], ['request_type' => 'partial']);

    expect(ntsNested(ntsCategory($first)))->toBe(ntsLayoutWithout())
        ->and(ntsStrip(ntsNested(ntsCategory($second))))->toBe(ntsNestedLayout($id, 'Moved'));
})->with('nts paths');

it('handles an EmbedsOne source relationship: refresh, move and delete', function () {
    NtsArticle::$nestedTargets = null;
    NtsArticle::$mainNestedTargets = ['meta.pick', 'sections.lead'];
    $first = ntsInsertCategory();
    $second = ntsInsertCategory();
    $article = (new NtsArticle)->storeWithSync(new Request, ['name' => 'First', 'categories' => '[]', 'main' => json_encode([['ref_id' => $first, 'name' => 'C']])]);
    $id = (string) $article->getKey();
    $mine = ['ref_id' => $id, 'name' => 'Stale'];
    foreach ([$first, $second] as $categoryId) {
        DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ['meta' => ['note' => 'n', 'pick' => $mine], 'sections' => [['title' => 'S', 'lead' => $mine]]]]);
    }

    $article->updateWithSync(new Request, ['name' => 'Renamed'], ['request_type' => 'partial']);
    expect(ntsStrip(ntsCategory($first)['meta']))->toBe(['note' => 'n', 'pick' => ['ref_id' => $id, 'name' => 'Renamed']]);

    $article->updateWithSync(new Request, ['main' => json_encode([['ref_id' => $second, 'name' => 'C']])], ['request_type' => 'partial']);
    expect(ntsCategory($first)['meta'])->toBe(['note' => 'n', 'pick' => null])
        ->and(ntsCategory($first)['sections'])->toBe([['title' => 'S', 'lead' => null]])
        ->and(ntsStrip(ntsCategory($second)['sections']))->toBe([['title' => 'S', 'lead' => ['ref_id' => $id, 'name' => 'Renamed']]]);

    $article->fresh()->destroyWithSync();
    expect(ntsCategory($second)['meta'])->toBe(['note' => 'n', 'pick' => null]);
});

it('writes only the targets inside the global scopes of the target model', function () {
    NtsCategory::$scope = fn ($query) => $query->where('tenant', 't1');
    $inside = ntsInsertCategory(['tenant' => 't1']);
    $outside = ntsInsertCategory(['tenant' => 't2']);
    $article = ntsStore([$inside, $outside]);
    $id = (string) $article->getKey();
    foreach ([$inside, $outside] as $categoryId) {
        DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'Stale')]);
    }

    $article->updateWithSync(new Request, ['name' => 'Scoped'], ['request_type' => 'partial']);
    expect(ntsStrip(ntsNested(ntsCategory($inside))))->toBe(ntsNestedLayout($id, 'Scoped'))
        ->and(ntsNested(ntsCategory($outside)))->toBe(ntsNestedLayout($id, 'Stale'));

    $article->fresh()->destroyWithSync();
    expect(ntsNested(ntsCategory($inside)))->toBe(ntsLayoutWithout())
        ->and(ntsNested(ntsCategory($outside)))->toBe(ntsNestedLayout($id, 'Stale'));
});

it('rejects an invalid nested target declaration before anything is written', function (mixed $declared, string $message) {
    NtsArticle::$nestedTargets = $declared;
    $categoryId = ntsInsertCategory();

    expect(fn () => ntsStore([$categoryId]))->toThrow(InvalidConfigurationException::class, $message);
    expect(DB::connection('mongodb')->getCollection('nts_articles')->countDocuments())->toBe(0)
        ->and(ntsCategory($categoryId)['articles'])->toBe([]);
})->with([
    'operator segment' => [['sections.$[].articles'], 'invalid segment "$[]"'],
    'dollar segment' => [['$where'], 'invalid segment "$where"'],
    'numeric position' => [['sections.0.articles'], 'invalid segment "0"'],
    'empty segment' => [['sections..articles'], 'invalid segment ""'],
    'unknown segment' => [['nope'], "'nope' is not an EmbedsOne / EmbedsMany relationship declared by Tests\\NestedFixtures\\NtsCategory"],
    'referenced segment' => [['sections.owner'], "'owner' is not an EmbedsOne / EmbedsMany relationship declared by Tests\\NestedFixtures\\NtsSection"],
    'scalar on the way' => [['name.articles'], "'name' is not an EmbedsOne / EmbedsMany relationship"],
    'other mini model' => [['related'], 'embeds Tests\\NestedFixtures\\NtsMiniCategory, not modelOnTarget'],
    'methodOnTarget' => [['articles'], "'articles' is methodOnTarget"],
    'repeated' => [['highlights', 'highlights'], 'invalid or repeated nested target path "highlights"'],
    'not a string' => [[['sections']], 'invalid or repeated nested target path ["sections"]'],
    'not a list' => ['sections.articles', 'nestedTargets must be a non-empty list of paths'],
    'empty list' => [[], 'nestedTargets must be a non-empty list of paths'],
    'map' => [['a' => 'highlights'], 'nestedTargets must be a non-empty list of paths'],
    'cycle' => [['sections.children.children'], "nested target path 'sections.children.children' is a cycle: it reaches Tests\\NestedFixtures\\NtsSection::children->Tests\\NestedFixtures\\NtsSection twice"],
    'too deep' => [['sections.children.rows.articles'], 'has 4 segments, more than nested_targets.max_depth (3)'],
]);

it('rejects a path deeper than a lowered max_depth, and an invalid budget configuration', function () {
    $categoryId = ntsInsertCategory();
    config()->set('laravel-mongo-auto-sync.nested_targets.max_depth', 2);
    expect(fn () => ntsStore([$categoryId]))->toThrow(InvalidConfigurationException::class, "'sections.rows.articles' has 3 segments, more than nested_targets.max_depth (2)");

    config()->set('laravel-mongo-auto-sync.nested_targets.max_depth', 3);
    config()->set('laravel-mongo-auto-sync.nested_targets.max_targets', '10');
    expect(fn () => ntsStore([$categoryId]))->toThrow(InvalidConfigurationException::class, 'nested_targets.max_targets must be a positive integer, got "10"');
    expect(DB::connection('mongodb')->getCollection('nts_articles')->countDocuments())->toBe(0);
});

it('rejects nested targets while the experimental flag is off', function () {
    config()->set('laravel-mongo-auto-sync.nested_targets.enabled', false);

    expect(fn () => ntsStore([ntsInsertCategory()]))->toThrow(InvalidConfigurationException::class, 'enable laravel-mongo-auto-sync.nested_targets.enabled');
    expect(DB::connection('mongodb')->getCollection('nts_articles')->countDocuments())->toBe(0);
});

it('rejects nested targets on a relationship without modelOnTarget', function () {
    expect(fn () => NestedTargets::paths(NtsArticle::class, 'x', ['nestedTargets' => ['highlights'], 'modelTarget' => NtsCategory::class]))
        ->toThrow(InvalidConfigurationException::class, 'nestedTargets need modelTarget and modelOnTarget');
});

it('fails with an explicit error before writing when the fan-out budget is exceeded', function () {
    config()->set('laravel-mongo-auto-sync.nested_targets.max_targets', 1);
    $first = ntsInsertCategory();
    $second = ntsInsertCategory();

    expect(fn () => ntsStore([$first, $second]))->toThrow(NestedTargetBudgetExceededException::class, "Relationship 'categories' of Tests\\NestedFixtures\\NtsArticle would write the nested copies of 2 target documents, more than nested_targets.max_targets (1): nothing was written.");
    expect(DB::connection('mongodb')->getCollection('nts_articles')->countDocuments())->toBe(0)
        ->and(ntsCategory($first)['articles'])->toBe([])
        ->and(ntsCategory($second)['articles'])->toBe([]);

    // a delete reaching too many targets is refused before the document is deleted
    config()->set('laravel-mongo-auto-sync.nested_targets.max_targets', 2);
    $article = ntsStore([$first, $second]);
    config()->set('laravel-mongo-auto-sync.nested_targets.max_targets', 1);
    expect(fn () => $article->destroyWithSync())->toThrow(NestedTargetBudgetExceededException::class);
    expect(ntsArticleDoc((string) $article->getKey()))->not->toBeNull();
});

it('fails the background job when the fan-out budget is exceeded', function () {
    $first = ntsInsertCategory();
    $second = ntsInsertCategory();
    $article = ntsStore([$first, $second]);
    config()->set('laravel-mongo-auto-sync.nested_targets.max_targets', 1);

    expect(fn () => (new NestedTargetSyncJob(NtsArticle::class, (string) $article->getKey(), 'categories', [$first, $second], []))->handle())
        ->toThrow(NestedTargetBudgetExceededException::class);
});

it('skips the background job of a relationship that no longer declares nested targets, or of a deleted source', function () {
    $categoryId = ntsInsertCategory();
    $article = ntsStore([$categoryId]);
    $id = (string) $article->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'Stale')]);

    NtsArticle::$nestedTargets = null;
    (new NestedTargetSyncJob(NtsArticle::class, $id, 'categories', [$categoryId], []))->handle();
    expect(ntsNested(ntsCategory($categoryId)))->toBe(ntsNestedLayout($id, 'Stale'));

    // the source is gone: its copies go, nothing is re-added
    NtsArticle::$nestedTargets = NtsArticle::PATHS;
    DB::connection('mongodb')->getCollection('nts_articles')->deleteOne(['_id' => new ObjectId($id)]);
    (new NestedTargetSyncJob(NtsArticle::class, $id, 'categories', [$categoryId], []))->handle();
    expect(ntsNested(ntsCategory($categoryId)))->toBe(ntsLayoutWithout());
});

it('queues the background job on the configured connection and queue, in the source context', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    config()->set('laravel-mongo-auto-sync.queue_connection', 'mongodb');
    config()->set('laravel-mongo-auto-sync.queue_name', 'nested');
    $categoryId = ntsInsertCategory();

    ntsStore([$categoryId]);

    $jobs = DB::connection('mongodb')->getCollection('jobs')->find(['queue' => 'nested'], NTS_TYPEMAP)->toArray();
    $names = array_map(fn ($job) => json_decode($job['payload'], true)['displayName'], $jobs);
    expect($names)->toContain(NestedTargetSyncJob::class);
    expect(runQueueWorker(['--queue' => 'nested']))->toBe(0);
});

it('joins the transaction of the operation', function () {
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if (! isset($hello['setName'])) {
        $this->markTestSkipped('Transactions need a replica set.');
    }
    $categoryId = ntsInsertCategory();
    $article = ntsStore([$categoryId]);
    $id = (string) $article->getKey();
    DB::connection('mongodb')->getCollection('nts_categories')->updateOne(['_id' => new ObjectId($categoryId)], ['$set' => ntsNestedLayout($id, 'First')]);

    $article->updateWithSync(new Request, ['name' => 'InTx'], ['request_type' => 'partial', 'transaction' => true]);

    expect(ntsStrip(ntsNested(ntsCategory($categoryId))))->toBe(ntsNestedLayout($id, 'InTx'));
});

it('is validated by mongo-sync:check-config', function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../NestedFixtures');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\NestedFixtures');

    expect(Artisan::call('mongo-sync:check-config'))->toBe(0, Artisan::output());

    NtsArticle::$nestedTargets = ['sections.$[].articles'];
    expect(Artisan::call('mongo-sync:check-config'))->toBe(1);
    expect(Artisan::output())->toContain('invalid segment "$[]"');
});
