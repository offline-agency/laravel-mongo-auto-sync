<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use Tests\Models\RefBook;
use Tests\Models\RefOwner;

/*
 * RefOwner owns its books through a custom local key (books.ref_owner_code = owner.code). The children of a
 * relationship were planned again after the parent was saved: a parent that took another parent's code (on
 * update or on create) adopted that parent's books and deleted them, and orphaned its own.
 */

/**
 * @return list<array{string, string}>
 */
function localKeyBooks(): array
{
    $books = DB::connection('mongodb')->getCollection('ref_books')
        ->find([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'], 'sort' => ['title' => 1]])->toArray();

    return array_map(fn (array $book) => [$book['title'], $book['ref_owner_code']], $books);
}

beforeEach(function () {
    foreach (['ref_owners', 'ref_books'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

function localKeyOwner(string $code, array $titles): RefOwner
{
    return (new RefOwner)->storeWithSync(new Request, [
        'name' => $code,
        'code' => $code,
        'books' => json_encode(array_map(fn (string $title) => ['title' => $title], $titles)),
    ]);
}

it('rejects an update that changes the local key of a referenced relationship', function (string $books) {
    $a = localKeyOwner('A', ['A1']);
    localKeyOwner('B', ['B1', 'B2']);

    expect(fn () => RefOwner::find($a->id)->updateWithSync(new Request, ['name' => 'A', 'code' => 'B', 'books' => $books]))
        ->toThrow(InvalidRequestException::class, "The local key 'code' of relationship 'books' cannot change");

    expect(localKeyBooks())->toBe([['A1', 'A'], ['B1', 'B'], ['B2', 'B']])
        ->and(RefOwner::find($a->id)->code)->toBe('A');
})->with(['empty payload' => ['[]'], 'new child' => ['[{"title":"A2"}]']]);

it('rejects a partial update that changes the local key, which would orphan the children', function () {
    $a = localKeyOwner('A', ['A1']);

    expect(fn () => RefOwner::find($a->id)->updateWithSync(new Request, ['code' => 'Z'], ['request_type' => 'partial']))
        ->toThrow(InvalidRequestException::class, "The local key 'code' of relationship 'books' cannot change");

    expect(localKeyBooks())->toBe([['A1', 'A']]);
});

it('rejects a new parent whose local key is already used by another parent', function () {
    localKeyOwner('B', ['B1', 'B2']);

    expect(fn () => (new RefOwner)->storeWithSync(new Request, ['name' => 'C', 'code' => 'B', 'books' => '[]']))
        ->toThrow(InvalidRequestException::class, "The local key 'code' of relationship 'books' is already used");

    expect(localKeyBooks())->toBe([['B1', 'B'], ['B2', 'B']])
        ->and(RefOwner::count())->toBe(1);
});

it('rejects a new parent whose local key would adopt existing children', function () {
    $orphan = new RefBook;
    $orphan->title = 'orphan';
    $orphan->ref_owner_code = 'B';
    $orphan->save();

    expect(fn () => (new RefOwner)->storeWithSync(new Request, ['name' => 'C', 'code' => 'B', 'books' => '[]']))
        ->toThrow(InvalidRequestException::class, "The local key 'code' of relationship 'books' is already used");

    expect(localKeyBooks())->toBe([['orphan', 'B']]);
});

it('keeps working when the local key does not change', function () {
    $a = localKeyOwner('A', ['A1']);
    localKeyOwner('B', ['B1']);

    RefOwner::find($a->id)->updateWithSync(new Request, ['name' => 'A renamed', 'code' => 'A', 'books' => '[{"title":"A2"}]']);

    expect(localKeyBooks())->toBe([['A2', 'A'], ['B1', 'B']])
        ->and(RefOwner::find($a->id)->name)->toBe('A renamed');
});

it('stores a new parent without a local key value', function () {
    $owner = (new RefOwner)->storeWithSync(new Request, ['name' => 'N', 'code' => null, 'books' => '[]']);

    expect(RefOwner::find($owner->id))->not->toBeNull();
});
