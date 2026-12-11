<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\SubItem;

/*
 * A target whose _id is stored as a 24-hex string (imported data, documents written by another client) is found
 * by the synchronous store, which queries `_id $in [string, ObjectId]`. The background job and the cleanup of
 * destroyWithSync() looked it up with whereIn('id'), which casts the string to an ObjectId: the target was missed.
 */

/**
 * @return list<array<string, mixed>>
 */
function stringHexSubItems(): array
{
    return DB::connection('mongodb')->getCollection('navigation')
        ->findOne([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])['sub_items'];
}

function stringHexSubItem(string $navigationId): SubItem
{
    return (new SubItem)->storeWithSync(new Request, [
        'text' => 's', 'code' => 's', 'href' => '/s',
        'navigation' => json_encode([['ref_id' => $navigationId, 'text' => 'nav', 'code' => 'nav', 'title' => 'Nav']]),
    ]);
}

beforeEach(function () {
    foreach (['navigation', 'sub_items'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    $this->hex = (string) new ObjectId;
    DB::connection('mongodb')->getCollection('navigation')->insertOne(['_id' => $this->hex, 'text' => 'nav', 'code' => 'nav', 'sub_items' => []]);
});

it('writes the copy on a string-hex target', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    $subItem = stringHexSubItem($this->hex);

    expect(stringHexSubItems())->toHaveCount(1)
        ->and(stringHexSubItems()[0]['ref_id'])->toBe($subItem->id);
})->with(['synchronous' => [false], 'background' => [true]]);

it('removes the copy from a string-hex target when the source is destroyed', function (bool $background) {
    $subItem = stringHexSubItem($this->hex);
    expect(stringHexSubItems())->toHaveCount(1);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    SubItem::find($subItem->id)->destroyWithSync();

    expect(stringHexSubItems())->toBe([]);
})->with(['synchronous' => [false], 'background' => [true]]);

it('removes the copy from a string-hex target the update leaves', function (bool $background) {
    $subItem = stringHexSubItem($this->hex);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);

    SubItem::find($subItem->id)->updateWithSync(new Request, ['text' => 's', 'code' => 's', 'href' => '/s', 'navigation' => '[]']);

    expect(stringHexSubItems())->toBe([]);
})->with(['synchronous' => [false], 'background' => [true]]);
