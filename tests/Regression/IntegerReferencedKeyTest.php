<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use Tests\Models\RefAuthor;
use Tests\Models\RegRoot;

/*
 * A referenced child whose _id is an integer (imported data) could not be updated nor deleted: the ownership
 * check looked it up with whereKey(), which casts the key to a string and missed it. The plan keyed the stored
 * children by the string of their id, so the integer 7 and the string "7" collapsed into one entry.
 */

/**
 * @return list<array{string, string}>
 */
function integerKeyBooks(): array
{
    $books = DB::connection('mongodb')->getCollection('ref_books')
        ->find([], ['sort' => ['title' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray();

    return array_map(fn (array $book) => [get_debug_type($book['_id']), $book['title']], $books);
}

beforeEach(function () {
    foreach (['ref_authors', 'ref_books', 'ref_profiles'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
    $this->author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'a', 'books' => '[]', 'profile' => '[]']);
});

/**
 * @param  list<int|string>  $ids
 */
function integerKeyInsert(string $authorId, array $ids): void
{
    foreach ($ids as $id) {
        DB::connection('mongodb')->getCollection('ref_books')->insertOne(['_id' => $id, 'title' => get_debug_type($id), 'ref_author_id' => $authorId]);
    }
}

it('updates an integer-keyed child', function () {
    integerKeyInsert($this->author->id, [7]);

    RefAuthor::find($this->author->id)->updateWithSync(new Request, ['name' => 'a', 'books' => json_encode([['id' => '7', 'title' => 'updated']]), 'profile' => '[]']);

    expect(integerKeyBooks())->toBe([['int', 'updated']]);
});

it('deletes an integer-keyed child left out of the payload', function () {
    integerKeyInsert($this->author->id, [7]);

    RefAuthor::find($this->author->id)->updateWithSync(new Request, ['name' => 'a', 'books' => '[]', 'profile' => '[]']);

    expect(integerKeyBooks())->toBe([]);
});

it('deletes an integer-keyed child with its parent', function () {
    DB::connection('mongodb')->getCollection('reg_roots')->drop();
    DB::connection('mongodb')->getCollection('reg_kids')->drop();
    $root = (new RegRoot)->storeWithSync(new Request(['name' => 'r', 'kids' => '[]']));
    DB::connection('mongodb')->getCollection('reg_kids')->insertOne(['_id' => 7, 'title' => 'k', 'reg_root_id' => $root->id]);

    RegRoot::find($root->id)->destroyWithSync();

    expect(DB::connection('mongodb')->getCollection('reg_kids')->countDocuments())->toBe(0);
});

it('keeps the children 7 and "7" apart', function () {
    integerKeyInsert($this->author->id, [7, '7']);

    // omitting both deletes both (one entry for the two used to leave one of them)
    RefAuthor::find($this->author->id)->updateWithSync(new Request, ['name' => 'a', 'books' => '[]', 'profile' => '[]']);
    expect(integerKeyBooks())->toBe([]);
});

it('rejects an id that matches both the integer and the string child', function () {
    integerKeyInsert($this->author->id, [7, '7']);

    expect(fn () => RefAuthor::find($this->author->id)->updateWithSync(new Request, ['name' => 'a', 'books' => json_encode([['id' => '7', 'title' => 'which one?']]), 'profile' => '[]']))
        ->toThrow(InvalidRequestException::class, "Ambiguous id in relationship 'books': it matches an integer id and a string id.");

    expect(integerKeyBooks())->toBe([['int', 'int'], ['string', 'string']]);
});
