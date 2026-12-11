<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use Tests\Models\Navigation;
use Tests\Models\NstShelf;
use Tests\Models\RefEvent;
use Tests\Models\SubItem;

/*
 * An update with an invalid embedded item (a missing field, a date that does not parse) used to clear and save
 * the stored list, and remove the source from its targets, before the error was thrown. Every embedded item must
 * be checked before the first write.
 */

/**
 * @return array<string, mixed>
 */
function embeddedRaw(string $collection): array
{
    return DB::connection('mongodb')->getCollection($collection)
        ->findOne([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

beforeEach(function () {
    foreach (['navigation', 'sub_items', 'ref_events', 'nst_shelves'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

/**
 * @param  array<string, mixed>  $item
 * @return array<string, mixed>
 */
function embeddedNavigationRequest(array $item): array
{
    return ['text' => 'n', 'code' => 'n', 'href' => '/n', 'date' => null, 'target' => '_self', 'title' => 'T', 'sub_items' => json_encode([$item])];
}

it('leaves the stored list and its targets untouched when an embedded item misses a field', function () {
    $subItem = new SubItem;
    $subItem->code = 's1';
    $subItem->href = '/s1';
    $subItem->text = ['en_US' => 's1'];
    $subItem->save();
    $navigation = (new Navigation)->storeWithSync(new Request, embeddedNavigationRequest(['ref_id' => $subItem->id, 'text' => 's1', 'code' => 's1', 'href' => '/s1']));
    expect(embeddedRaw('sub_items')['navigation']['ref_id'])->toBe($navigation->id);

    expect(fn () => Navigation::find($navigation->id)->updateWithSync(new Request, ['text' => 'changed'] + embeddedNavigationRequest(['ref_id' => $subItem->id, 'text' => 's1', 'href' => '/s1'])))
        ->toThrow(InvalidConfigurationException::class, "Error - code attribute not found in relationship 'sub_items'");

    $stored = embeddedRaw('navigation');
    expect($stored['text'])->toBe('n')
        ->and($stored['sub_items'])->toHaveCount(1)
        ->and($stored['sub_items'][0]['code'])->toBe('s1')
        ->and(embeddedRaw('sub_items')['navigation']['ref_id'])->toBe($navigation->id);
});

it('rejects an embedded date that does not parse before anything is written', function (string $relation) {
    $event = (new RefEvent)->storeWithSync(new Request, [
        'name' => 'E',
        'starts_at' => null,
        'main_slot' => json_encode([['label' => 'main', 'due_at' => '2026-01-01 10:00:00', 'updated_at' => null]]),
        'slots' => json_encode([['label' => 's1', 'due_at' => null, 'updated_at' => null]]),
    ]);
    $request = [
        'name' => 'E2',
        'starts_at' => null,
        'main_slot' => json_encode([['label' => 'main', 'due_at' => '2026-01-01 10:00:00', 'updated_at' => null]]),
        'slots' => json_encode([['label' => 's1', 'due_at' => null, 'updated_at' => null]]),
    ];
    $request[$relation] = json_encode([['label' => 'bad', 'due_at' => 'not a date', 'updated_at' => null]]);

    expect(fn () => RefEvent::find($event->id)->updateWithSync(new Request, $request))
        ->toThrow(InvalidRequestException::class, "Invalid date for 'due_at' in relationship '{$relation}'");

    $stored = embeddedRaw('ref_events');
    expect($stored['name'])->toBe('E')
        ->and($stored['slots'])->toHaveCount(1)
        ->and($stored['slots'][0]['label'])->toBe('s1')
        ->and($stored['main_slot']['label'])->toBe('main');
})->with(['EmbedsMany' => ['slots'], 'EmbedsOne' => ['main_slot']]);

it('rejects an invalid embedded item when storing, before the source is written', function () {
    expect(fn () => (new Navigation)->storeWithSync(new Request, embeddedNavigationRequest(['ref_id' => 'x', 'text' => 's1', 'href' => '/s1'])))
        ->toThrow(InvalidConfigurationException::class, "Error - code attribute not found in relationship 'sub_items'");

    expect(Navigation::count())->toBe(0);
});

it('checks the documents of a nested embedded relationship before anything is written', function () {
    $box = json_encode([['ref_id' => 'box-1', 'label' => 'Box']]);
    $shelf = (new NstShelf)->storeWithSync(new Request(['name' => 'Shelf', 'boxes' => $box, 'boxes-tags-0' => json_encode([['ref_id' => 'tag-1', 'text' => 'Red']])]));

    expect(fn () => NstShelf::find($shelf->id)->updateWithSync(new Request(['name' => 'Changed', 'boxes' => $box, 'boxes-tags-0' => json_encode([['ref_id' => 'tag-1']])])))
        ->toThrow(InvalidConfigurationException::class, "Error - text attribute not found in relationship 'tags'");

    $stored = embeddedRaw('nst_shelves');
    expect($stored['name'])->toBe('Shelf')
        ->and($stored['boxes'][0]['tags'])->toBe([['ref_id' => 'tag-1', 'text' => 'Red']]);
});

it('accepts an empty EmbedsOne document', function () {
    $event = (new RefEvent)->storeWithSync(new Request, [
        'name' => 'E',
        'starts_at' => null,
        'main_slot' => json_encode([['label' => 'main', 'due_at' => null, 'updated_at' => null]]),
        'slots' => '[]',
    ]);

    RefEvent::find($event->id)->updateWithSync(new Request, ['name' => 'E', 'starts_at' => null, 'main_slot' => json_encode([null]), 'slots' => '[]']);

    expect(embeddedRaw('ref_events')['main_slot'])->toBeEmpty();
});

it('rejects a partial request that leaves out a nested relationship of an embedded document before writing', function () {
    $box = json_encode([['ref_id' => 'box-1', 'label' => 'Box']]);
    $shelf = (new NstShelf)->storeWithSync(new Request(['name' => 'Shelf', 'boxes' => $box, 'boxes-tags-0' => json_encode([['ref_id' => 'tag-1', 'text' => 'Red']])]));

    // the embedded box is rebuilt from the request: without its tags it used to fail after the shelf was saved
    expect(fn () => NstShelf::find($shelf->id)->updateWithSync(new Request(['name' => 'Changed', 'boxes' => json_encode([['ref_id' => 'box-1', 'label' => 'Renamed']])]), [], ['request_type' => 'partial']))
        ->toThrow(InvalidRequestException::class, "Error - 'boxes-tags-0' attribute not found in the request.");

    $stored = embeddedRaw('nst_shelves');
    expect($stored['name'])->toBe('Shelf')
        ->and($stored['boxes'][0]['label'])->toBe('Box');
});
