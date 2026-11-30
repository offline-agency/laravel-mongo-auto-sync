<?php

/*
 * The integer 7 and the string "7" are two MongoDB documents. A reference keeps its BSON type through the payload,
 * the embedded copy, the target lookup, the observer, the background job and the removals, on the synchronous and
 * on the background path.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Models\Navigation;
use Tests\Models\SubItem;

/**
 * @return list<array<string, mixed>>
 */
function typedDocuments(string $collection, array $filter = []): array
{
    return DB::connection('mongodb')->getCollection($collection)
        ->find($filter, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray();
}

/**
 * The ref_id values (raw, typed) of the sub item copies on the navigation whose _id is $id.
 *
 * @return list<mixed>
 */
function subItemRefs(int|string $id): array
{
    return array_column(typedDocuments('navigation', ['_id' => $id])[0]['sub_items'] ?? [], 'ref_id');
}

function typedSubItem(int|string $id, string $code, int|string $navigation): SubItem
{
    $subItem = new SubItem;
    $subItem->id = $id;

    return $subItem->storeWithSync(new Request, ['text' => $code, 'code' => $code, 'href' => "/{$code}", 'navigation' => navigationPayload($navigation)]);
}

/**
 * The navigation document a form sends, with the ref_id as typed.
 */
function navigationPayload(int|string $navigation): string
{
    return json_encode([['ref_id' => $navigation, 'text' => 'nav', 'code' => 'nav', 'title' => 'Nav']]);
}

beforeEach(function () {
    $database = DB::connection('mongodb');
    $database->getCollection('navigation')->deleteMany(['_id' => ['$in' => [7, '7']]]);
    $database->getCollection('sub_items')->deleteMany(['_id' => ['$in' => [123, '123']]]);
    // a PHP array cannot hold both keys: 7 and "7" are the same array key
    foreach ([[7, 'integer'], ['7', 'digits']] as [$id, $code]) {
        $database->getCollection('navigation')->insertOne(['_id' => $id, 'text' => $code, 'code' => $code, 'sub_items' => []]);
    }
});

dataset('sync paths', ['synchronous' => false, 'background' => true]);

test('a reference to the integer target is stored, copied and removed on the integer target only', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    $number = typedSubItem(123, 'number', 7);
    $digits = typedSubItem('123', 'digits', '7');

    expect(typedDocuments('sub_items', ['_id' => 123])[0]['navigation']['ref_id'])->toBe(7)
        ->and(typedDocuments('sub_items', ['_id' => '123'])[0]['navigation']['ref_id'])->toBe('7')
        ->and(subItemRefs(7))->toBe([123])
        ->and(subItemRefs('7'))->toBe(['123']);

    $number->destroyWithSync();

    expect(typedDocuments('sub_items', ['_id' => 123]))->toBe([])
        ->and(subItemRefs(7))->toBe([])
        ->and(subItemRefs('7'))->toBe(['123'])
        ->and(typedDocuments('sub_items', ['_id' => '123']))->toHaveCount(1);

    $digits->destroyWithSync();
    expect(subItemRefs('7'))->toBe([]);
})->with('sync paths');

test('moving a source from the integer target to the string twin moves its copy', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $number = typedSubItem(123, 'number', 7);

    $number->updateWithSync(new Request, ['text' => 'number', 'code' => 'number', 'href' => '/number', 'navigation' => navigationPayload('7')]);

    expect(typedDocuments('sub_items', ['_id' => 123])[0]['navigation']['ref_id'])->toBe('7')
        ->and(subItemRefs(7))->toBe([])
        ->and(subItemRefs('7'))->toBe([123]);
})->with('sync paths');

test('a background job finds the integer source and the integer target by their typed keys', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    typedSubItem('123', 'digits', 7);
    $number = typedSubItem(123, 'number', 7);
    $relation = $number->getMongoRelation()['navigation'];

    // a retry of the upsert job of the integer source changes nothing; the string source keeps its own copy
    (new SyncTargetJob(SubItem::class, 123, 'navigation', $relation, [7]))->handle();
    expect(subItemRefs(7))->toBe(['123', 123]);

    // a job queued with the string form of the integer key (before this change) finds the string source only
    (new SyncTargetJob(SubItem::class, '123', 'navigation', $relation, [], ['7']))->handle();
    expect(subItemRefs(7))->toBe(['123', 123])
        ->and(subItemRefs('7'))->toBe([]);
});

test('the analysis finds the back reference of an integer source', function () {
    foreach (['navigation', 'sub_items'] as $collection) {
        DB::table($collection)->truncate();
    }
    foreach ([[7, 'integer'], ['7', 'digits']] as [$id, $code]) {
        DB::connection('mongodb')->getCollection('navigation')->insertOne(['_id' => $id, 'text' => $code, 'code' => $code, 'sub_items' => []]);
    }
    typedSubItem(123, 'number', 7);
    typedSubItem('123', 'digits', '7');
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/AnalyseFixtures/Healthy');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\AnalyseFixtures\Healthy');
    config()->set('laravel-mongo-auto-sync.other_models', []);

    expect(Artisan::call('mongo-sync:analyse'))->toBe(0)
        ->and(Artisan::output())->toContain('Analysis finished: 0 anomalies, 0 errors');

    // the string source's copy on the integer target does not stand for the integer source
    DB::connection('mongodb')->getCollection('navigation')->updateOne(['_id' => 7], ['$set' => ['sub_items' => [['ref_id' => '123', 'code' => 'c']]]]);
    expect(Artisan::call('mongo-sync:analyse'))->not->toBe(0)
        ->and(Artisan::output())->toContain('SubItem 123 links to Tests\\Models\\Navigation 7, but target missing back reference');
});

test('ids are compared by BSON type', function () {
    expect(SyncHelper::idKey(7))->not->toBe(SyncHelper::idKey('7'))
        ->and(SyncHelper::uniqueIds([7, '7', 7, 'a', '7']))->toBe([7, '7', 'a'])
        ->and(SyncHelper::diffIds([7, '7', 'a'], ['7']))->toBe([7, 'a'])
        ->and(SyncHelper::intersectIds([7, '7', 'a'], [7, 'b']))->toBe([7])
        ->and(SyncHelper::idVariants(7))->toBe([7]);
});
