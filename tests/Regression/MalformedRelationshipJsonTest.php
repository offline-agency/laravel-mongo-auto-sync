<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use Tests\Models\RefAuthor;
use Tests\Models\RefEvent;

/*
 * A relationship payload that is not valid JSON used to be read as an empty relationship: an update deleted every
 * referenced child and cleared embedded lists. It must be rejected before anything is written.
 */

/**
 * @return list<array<string, mixed>>
 */
function malformedRaw(string $collection): array
{
    return DB::connection('mongodb')->getCollection($collection)
        ->find([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray();
}

beforeEach(function () {
    foreach (['ref_authors', 'ref_books', 'ref_profiles', 'ref_events'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

function malformedAuthor(): RefAuthor
{
    return (new RefAuthor)->storeWithSync(new Request, [
        'name' => 'A',
        'books' => json_encode([['title' => 'A1'], ['title' => 'A2']]),
        'profile' => json_encode([['bio' => 'x']]),
    ]);
}

function malformedEvent(): RefEvent
{
    return (new RefEvent)->storeWithSync(new Request, [
        'name' => 'E',
        'starts_at' => null,
        'main_slot' => json_encode([['label' => 'main', 'due_at' => null, 'updated_at' => null]]),
        'slots' => json_encode([['label' => 's1', 'due_at' => null, 'updated_at' => null]]),
    ]);
}

it('rejects malformed JSON on a referenced relationship without deleting the children', function (string $relation, string $payload) {
    $author = malformedAuthor();
    $request = ['name' => 'A2', 'books' => '[]', 'profile' => '[]'];
    $request[$relation] = $payload;

    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, $request))
        ->toThrow(InvalidRequestException::class, "Invalid JSON in relationship '{$relation}'");

    expect(malformedRaw('ref_books'))->toHaveCount(2)
        ->and(malformedRaw('ref_profiles'))->toHaveCount(1)
        ->and(malformedRaw('ref_authors')[0]['name'])->toBe('A');
})->with([
    'HasMany list' => ['books', '[{'],
    'HasOne object' => ['profile', '{"bad'],
    'plain text' => ['books', 'not json'],
]);

it('rejects malformed JSON on an embedded relationship without clearing it', function (string $relation, string $payload) {
    $event = malformedEvent();
    $request = [
        'name' => 'E2',
        'starts_at' => null,
        'main_slot' => json_encode([['label' => 'main', 'due_at' => null, 'updated_at' => null]]),
        'slots' => json_encode([['label' => 's1', 'due_at' => null, 'updated_at' => null]]),
    ];
    $request[$relation] = $payload;

    expect(fn () => RefEvent::find($event->id)->updateWithSync(new Request, $request))
        ->toThrow(InvalidRequestException::class, "Invalid JSON in relationship '{$relation}'");

    $stored = malformedRaw('ref_events')[0];
    expect($stored['name'])->toBe('E')
        ->and($stored['slots'])->toHaveCount(1)
        ->and($stored['main_slot']['label'])->toBe('main');
})->with([
    'EmbedsMany' => ['slots', '[{'],
    'EmbedsOne' => ['main_slot', '{"label":'],
]);

it('rejects malformed JSON when storing, before the source is written', function () {
    expect(fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => '[{', 'profile' => '[]']))
        ->toThrow(InvalidRequestException::class, "Invalid JSON in relationship 'books'");

    expect(malformedRaw('ref_authors'))->toBe([])
        ->and(malformedRaw('ref_books'))->toBe([]);
});

it('still accepts the explicit ways to clear a relationship', function (?string $clear) {
    $author = malformedAuthor();

    RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'books' => $clear, 'profile' => $clear]);

    expect(malformedRaw('ref_books'))->toBe([])
        ->and(malformedRaw('ref_profiles'))->toBe([]);
})->with([
    'empty string' => [''],
    'JSON null' => ['null'],
    'empty list' => ['[]'],
    'null' => [null],
]);
