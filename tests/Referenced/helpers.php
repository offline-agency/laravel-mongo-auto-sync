<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Models\RefAuthor;
use Tests\Models\RefBook;

/*
 * Helpers of the referenced-relationship tests (OwnershipTest, OptOutInteractionTest), loaded with require_once
 * by each file that uses them, so every file also runs on its own.
 */

/**
 * Raw documents of every collection touched by referenced writes, to prove that a rejected request
 * changed nothing (values and timestamps included).
 *
 * @return array<string, list<array<string, mixed>>>
 */
function ownershipSnapshot(): array
{
    $snapshot = [];
    foreach (['ref_authors', 'ref_books', 'ref_profiles'] as $collection) {
        $snapshot[$collection] = DB::connection('mongodb')->getCollection($collection)
            ->find([], ['sort' => ['_id' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])
            ->toArray();
    }

    return $snapshot;
}

/**
 * @param  list<array<string, mixed>>  $books
 * @param  array<string, mixed>|null  $profile
 */
function ownershipAuthor(string $name, array $books, ?array $profile = null): RefAuthor
{
    return (new RefAuthor)->storeWithSync(new Request, [
        'name' => $name,
        'books' => json_encode($books),
        'profile' => json_encode($profile === null ? [] : [$profile]),
    ]);
}

function ownershipBook(RefAuthor $author, string $title): RefBook
{
    $book = RefBook::where('ref_author_id', $author->id)->where('title', $title)->first();
    expect($book)->not->toBeNull();

    return $book;
}
