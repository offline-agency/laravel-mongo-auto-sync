<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use Tests\Models\Article;
use Tests\Models\Navigation;
use Tests\Models\NstShelf;
use Tests\Models\SubItem;
use Tests\Models\VldPlain;

const VALIDATION_SECRET = 'sentinel-55-secret';

beforeEach(function () {
    foreach (['navigation', 'sub_items', 'articles', 'categories', 'vld_plains', 'nst_shelves'] as $collection) {
        DB::table($collection)->truncate();
    }
});

function articleFields(): array
{
    return ['autoincrement_id' => 1, 'title' => 't', 'content' => 'c', 'slug' => 's', 'visibility' => 'public', 'status' => 'published', 'is_deleted' => false, 'is_active' => true];
}

function navigationFields(): array
{
    return ['text' => 'nav', 'code' => 'N1', 'href' => 'https://n', 'date' => '2026-01-01', 'target' => '_blank', 'title' => 'Nav'];
}

/** Raw documents of a collection, JSON encoded, to compare before/after. */
function rawDocuments(string $collection): array
{
    return array_map(fn ($doc) => json_encode($doc), DB::connection('mongodb')->getCollection($collection)->find([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray());
}

dataset('missing relationship keys', [
    'EmbedsOne with target' => [SubItem::class, 'sub_items', fn () => ['text' => 'x', 'code' => 'c', 'href' => 'h'], 'navigation'],
    'EmbedsMany with target' => [Navigation::class, 'navigation', fn () => navigationFields(), 'sub_items'],
    'EmbedsOne without target' => [Article::class, 'articles', fn () => articleFields() + ['categories' => '[]'], 'primarycategory'],
    'EmbedsMany with target (second key)' => [Article::class, 'articles', fn () => articleFields() + ['primarycategory' => '[]'], 'categories'],
]);

test('storeWithSync rejects a full request without a relationship key before writing or dispatching', function (string $class, string $collection, Closure $fields, string $missing, bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $this->createNavigation();
    $targetsBefore = rawDocuments('navigation');
    Queue::fake();

    $error = null;
    try {
        (new $class)->storeWithSync(new Request(['password' => VALIDATION_SECRET]), $fields());
    } catch (InvalidRequestException $e) {
        $error = $e;
    }

    expect($error)->not->toBeNull();
    expect($error->getMessage())->toBe("Missing relationship '{$missing}' in the request.");
    expect(DB::table($collection)->count())->toBe($collection === 'navigation' ? 1 : 0);
    expect(rawDocuments('navigation'))->toBe($targetsBefore);
    Queue::assertNothingPushed();
})->with('missing relationship keys')->with(['sync path' => false, 'background' => true]);

test('updateWithSync rejects a full request without a relationship key and leaves the documents unchanged', function (bool $background) {
    $navigation = $this->createNavigation();
    $subItem = $this->createSubItems(['text' => 'original', 'navigation' => $this->getMiniNavigation($navigation->id)]);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $before = [rawDocuments('sub_items'), rawDocuments('navigation')];
    Queue::fake();

    expect(fn () => $subItem->updateWithSync(new Request(['password' => VALIDATION_SECRET]), ['text' => 'changed', 'code' => 'c', 'href' => 'h']))
        ->toThrow(InvalidRequestException::class, "Missing relationship 'navigation' in the request.");

    expect([rawDocuments('sub_items'), rawDocuments('navigation')])->toBe($before);
    Queue::assertNothingPushed();
})->with(['sync path' => false, 'background' => true]);

test('a relationship given only through additionalData satisfies the check', function () {
    $navigation = $this->createNavigation();

    $subItem = (new SubItem)->storeWithSync(new Request, ['text' => 'x', 'code' => 'c', 'href' => 'h', 'navigation' => $this->getMiniNavigation($navigation->id)]);

    expect(SyncHelper::sameId($subItem->navigation->ref_id, $navigation->id))->toBeTrue();
});

test('explicit empty values are accepted as present and store an empty relationship', function (mixed $empty) {
    $subItem = (new SubItem)->storeWithSync(new Request, ['text' => 'x', 'code' => 'c', 'href' => 'h', 'navigation' => $empty]);
    $navigation = (new Navigation)->storeWithSync(new Request, navigationFields() + ['sub_items' => $empty]);

    expect($subItem->navigation?->ref_id)->toBeNull();
    expect($navigation->sub_items)->toHaveCount(0);
})->with(['null' => [null], 'empty string' => [''], 'JSON empty list' => ['[]']]);

test('a partial update keeps omitted relationships and propagates the updated fields to their copies', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $navigation = $this->createNavigation(['text' => 'nav before']);
    $subItem = $this->createSubItems(['text' => 'item before', 'navigation' => $this->getMiniNavigation($navigation->id)]);

    $subItem->updateWithSync(new Request, ['text' => 'item after'], ['request_type' => 'partial']);
    Navigation::find($navigation->id)->updateWithSync(new Request, ['text' => 'nav after'], ['request_type' => 'partial']);

    $storedNavigation = Navigation::find($navigation->id);
    $storedSubItem = SubItem::find($subItem->id);
    expect(collect($storedNavigation->sub_items)->pluck('ref_id')->map(fn ($id) => (string) $id)->all())->toBe([(string) $subItem->id]);
    expect(getTranslatedContent($storedNavigation->sub_items[0]->text))->toBe('item after');
    expect(SyncHelper::sameId($storedSubItem->navigation->ref_id, $navigation->id))->toBeTrue();
    expect($storedSubItem->navigation->text)->toBe('nav after');
})->with(['sync path' => false, 'background' => true]);

test('the same instance can be updated partially and then fully', function () {
    $navigation = $this->createNavigation();
    $subItem = $this->createSubItems(['navigation' => $this->getMiniNavigation($navigation->id)]);

    $subItem->updateWithSync(new Request, ['text' => 'partial'], ['request_type' => 'partial']);

    expect(fn () => $subItem->updateWithSync(new Request, ['text' => 'full', 'code' => 'c', 'href' => 'h']))
        ->toThrow(InvalidRequestException::class, "Missing relationship 'navigation' in the request.");
    $subItem->updateWithSync(new Request, ['text' => 'full', 'code' => 'c', 'href' => 'h', 'navigation' => $this->getMiniNavigation($navigation->id)]);
    expect(getTranslatedContent(SubItem::find($subItem->id)->text))->toBe('full');
});

test('a model without relationships is stored and updated without relationship keys', function () {
    $model = (new VldPlain)->storeWithSync(new Request, ['name' => 'first']);
    $model->updateWithSync(new Request, ['name' => 'second']);

    expect(VldPlain::find($model->id)->name)->toBe('second');
});

test('a missing plain field is reported by name without the request content', function () {
    expect(fn () => (new VldPlain)->storeWithSync(new Request(['password' => VALIDATION_SECRET]), []))
        ->toThrow(function (InvalidRequestException $e) {
            expect($e->getMessage())->toContain("'name'")->not->toContain(VALIDATION_SECRET);
        });
});

test('updateWithSync rejects a missing key for EmbedsMany with target and for a relation without target', function (string $missing, bool $background) {
    $article = (new Article)->storeWithSync(new Request, articleFields() + ['primarycategory' => '[]', 'categories' => '[]']);
    $navigation = (new Navigation)->storeWithSync(new Request, navigationFields() + ['sub_items' => '[]']);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $before = [rawDocuments('articles'), rawDocuments('navigation')];
    Queue::fake();

    $call = match ($missing) {
        'sub_items' => fn () => $navigation->updateWithSync(new Request(['password' => VALIDATION_SECRET]), ['text' => 'changed'] + navigationFields()),
        'primarycategory' => fn () => $article->updateWithSync(new Request(['password' => VALIDATION_SECRET]), ['title' => 'changed', 'categories' => '[]'] + articleFields()),
    };

    expect($call)->toThrow(InvalidRequestException::class, "Missing relationship '{$missing}' in the request.");
    expect([rawDocuments('articles'), rawDocuments('navigation')])->toBe($before);
    Queue::assertNothingPushed();
})->with(['EmbedsMany with target' => ['sub_items'], 'EmbedsOne without target' => ['primarycategory']])
    ->with(['sync path' => false, 'background' => true]);

test('explicit empty values on update empty the relationship', function (mixed $empty) {
    $navigation = $this->createNavigation();
    $subItem = $this->createSubItems(['navigation' => $this->getMiniNavigation($navigation->id)]);

    $updated = $subItem->updateWithSync(new Request, ['text' => 'x', 'code' => 'c', 'href' => 'h', 'navigation' => $empty]);

    expect($updated->navigation?->ref_id)->toBeNull();
})->with(['null' => [null], 'empty string' => [''], 'JSON empty list' => ['[]']]);

test('with missing_relationships keep, a full update keeps omitted relationships and refreshes their targets', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'keep');
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    $navigation = $this->createNavigation(['text' => 'nav before']);
    $subItem = $this->createSubItems(['text' => 'item before', 'navigation' => $this->getMiniNavigation($navigation->id)]);
    $copyBefore = (array) DB::connection('mongodb')->getCollection('navigation')->findOne(['_id' => new ObjectId($navigation->id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['sub_items'][0];

    $subItem->updateWithSync(new Request, ['text' => 'item after', 'code' => $subItem->code, 'href' => $subItem->href]);
    Navigation::find($navigation->id)->updateWithSync(new Request, ['text' => 'nav after'] + navigationFields());

    $storedNavigation = Navigation::find($navigation->id);
    $storedSubItem = SubItem::find($subItem->id);
    $copyAfter = (array) DB::connection('mongodb')->getCollection('navigation')->findOne(['_id' => new ObjectId($navigation->id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['sub_items'][0];
    expect(collect($storedNavigation->sub_items)->pluck('ref_id')->map(fn ($id) => (string) $id)->all())->toBe([(string) $subItem->id])
        // the copy is kept whole: only the field the sub item changed differs
        ->and(array_diff_key($copyAfter, ['text' => 1, 'updated_at' => 1, 'created_at' => 1]))->toEqual(array_diff_key($copyBefore, ['text' => 1, 'updated_at' => 1, 'created_at' => 1]))
        ->and(getTranslatedContent($storedNavigation->sub_items[0]->text))->toBe('item after')
        ->and(SyncHelper::sameId($storedSubItem->navigation->ref_id, $navigation->id))->toBeTrue()
        ->and($storedSubItem->navigation->text)->toBe('nav after');
})->with(['sync path' => false, 'background' => true]);

test('with missing_relationships keep, a full store without relationship keys stores them empty', function () {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'keep');

    $navigation = (new Navigation)->storeWithSync(new Request, navigationFields());
    $subItem = (new SubItem)->storeWithSync(new Request, ['text' => 'x', 'code' => 'c', 'href' => 'h']);

    $raw = fn (string $collection, string $id) => DB::connection('mongodb')->getCollection($collection)->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    $explicit = (new Navigation)->storeWithSync(new Request, navigationFields() + ['sub_items' => null]);

    // the same document as an explicit null
    expect($raw('navigation', $navigation->id))->toHaveKey('sub_items')
        ->and($raw('navigation', $navigation->id)['sub_items'])->toBe($raw('navigation', $explicit->id)['sub_items'])
        ->and($raw('sub_items', $subItem->id))->toHaveKey('navigation');
});

test('with missing_relationships keep, a store leaves the request of the caller as it was', function () {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'keep');
    $request = new Request(navigationFields());

    (new Navigation)->storeWithSync($request);

    expect($request->has('sub_items'))->toBeFalse()
        ->and($request->all())->toBe(navigationFields());
});

test('with missing_relationships keep, a store on a stored document keeps its omitted relationships', function () {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'keep');
    $navigation = $this->createNavigation();
    $subItem = $this->createSubItems(['navigation' => $this->getMiniNavigation($navigation->id)]);

    Navigation::find($navigation->id)->storeWithSync(new Request, ['text' => 'stored again'] + navigationFields());

    $stored = Navigation::find($navigation->id);
    expect(collect($stored->sub_items)->pluck('ref_id')->map(fn ($id) => (string) $id)->all())->toBe([(string) $subItem->id])
        ->and($stored->text)->toBe('stored again');
});

test('with missing_relationships keep, an embedded document still needs its own relationships', function () {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'keep');
    $box = json_encode([['ref_id' => 'box-1', 'label' => 'Box']]);
    $shelf = (new NstShelf)->storeWithSync(new Request(['name' => 'Shelf', 'boxes' => $box, 'boxes-tags-0' => json_encode([['ref_id' => 'tag-1', 'text' => 'Red']])]));
    $tags = fn (): array => DB::connection('mongodb')->getCollection('nst_shelves')
        ->findOne(['_id' => new ObjectId($shelf->id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['boxes'][0]['tags'];
    expect($tags())->toBe([['ref_id' => 'tag-1', 'text' => 'Red']]);

    // the embedded box is rebuilt from the request: omitting its tags would drop them, it is refused as before
    expect(fn () => NstShelf::find($shelf->id)->updateWithSync(new Request(['name' => 'Shelf', 'boxes' => $box])))
        ->toThrow(InvalidRequestException::class, "Error - 'boxes-tags-0' attribute not found in the request.");
    expect($tags())->toBe([['ref_id' => 'tag-1', 'text' => 'Red']]);
});

test('with missing_relationships keep, a missing plain field is still reported', function () {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'keep');
    $navigation = $this->createNavigation();

    expect(fn () => $navigation->updateWithSync(new Request, ['text' => 'only the text']))
        ->toThrow(InvalidRequestException::class, "Error - 'code' attribute not found in the request.");
});

test('an unknown missing_relationships value is a configuration error', function () {
    config()->set('laravel-mongo-auto-sync.missing_relationships', 'ignore');

    expect(fn () => (new Navigation)->storeWithSync(new Request, navigationFields()))
        ->toThrow(InvalidConfigurationException::class, "Invalid 'missing_relationships' configuration: expected 'throw' or 'keep', got ignore.");
});
