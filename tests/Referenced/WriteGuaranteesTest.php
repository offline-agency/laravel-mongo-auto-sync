<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;
use Tests\Models\RefAuthor;
use Tests\Models\RefBook;
use Tests\Models\RefSoftChild;
use Tests\Models\RefSoftParent;

/**
 * @return array<string, mixed>|null
 */
function guaranteesRawBook(string $id): ?array
{
    $document = DB::connection('mongodb')->getCollection('ref_books')
        ->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return is_array($document) ? $document : null;
}

function guaranteesReparent(string $bookId, string $authorId): void
{
    DB::connection('mongodb')->getCollection('ref_books')
        ->updateOne(['_id' => new ObjectId($bookId)], ['$set' => ['ref_author_id' => $authorId, 'title' => 'taken over']]);
}

// Limit 1 – the constrained write itself is the ownership check: no "after" event for a write that matched nothing
it('fires no updated event for a child that changes owner between the check and the write', function () {
    $a = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1']]), 'profile' => '[]']);
    $b = (new RefAuthor)->storeWithSync(new Request, ['name' => 'B', 'books' => '[]', 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $a->id)->first();
    $updated = [];
    RefBook::updated(function (RefBook $book) use (&$updated) {
        $updated[] = (string) $book->id;
    });
    // inside the window: after any pre-check, right before the update query runs
    RefBook::saving(function (RefBook $book) use ($a1, $b) {
        if ((string) $book->id === (string) $a1->id && $book->title === 'A1 v2') {
            guaranteesReparent($a1->id, $b->id);
        }
    });

    expect(fn () => RefAuthor::find($a->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, 'title' => 'A1 v2'],
    ])]))->toThrow(ReferencedConflictException::class, "A referenced document of relationship 'books' changed owner while it was being written.");

    expect($updated)->toBe([]);
    $raw = guaranteesRawBook($a1->id);
    expect($raw['ref_author_id'])->toBe($b->id)->and($raw['title'])->toBe('taken over');
});

it('skips, without a deleted event, a left-out child that changes owner between the check and the delete', function () {
    $a = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1'], ['title' => 'A2']]), 'profile' => '[]']);
    $b = (new RefAuthor)->storeWithSync(new Request, ['name' => 'B', 'books' => '[]', 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $a->id)->where('title', 'A1')->first();
    $a2 = RefBook::where('ref_author_id', $a->id)->where('title', 'A2')->first();
    $deleted = [];
    RefBook::deleted(function (RefBook $book) use (&$deleted) {
        $deleted[] = (string) $book->id;
    });
    RefBook::deleting(function (RefBook $book) use ($a2, $b) {
        if ((string) $book->id === (string) $a2->id) {
            guaranteesReparent($a2->id, $b->id);
        }
    });

    RefAuthor::find($a->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, 'title' => 'A1'],
    ])]);

    expect($deleted)->toBe([]);
    expect(guaranteesRawBook($a2->id)['ref_author_id'])->toBe($b->id);
    expect(RefBook::where('ref_author_id', $a->id)->pluck('title')->all())->toBe(['A1']);
});

it('deletes the children a parent owns on destroyWithSync and skips one taken over meanwhile', function () {
    $a = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1'], ['title' => 'A2']]), 'profile' => '[]']);
    $b = (new RefAuthor)->storeWithSync(new Request, ['name' => 'B', 'books' => '[]', 'profile' => '[]']);
    $a2 = RefBook::where('ref_author_id', $a->id)->where('title', 'A2')->first();
    $deleted = [];
    RefBook::deleted(function (RefBook $book) use (&$deleted) {
        $deleted[] = $book->title;
    });
    RefBook::deleting(function (RefBook $book) use ($a2, $b) {
        if ((string) $book->id === (string) $a2->id) {
            guaranteesReparent($a2->id, $b->id);
        }
    });

    $author = new class extends RefAuthor
    {
        public function getMongoRelation(): array
        {
            $relations = parent::getMongoRelation();
            $relations['books']['onParentDelete'] = 'delete';

            return $relations;
        }
    };
    $author->newQuery()->find($a->id)->destroyWithSync();

    expect($deleted)->toBe(['A1']);
    expect(guaranteesRawBook($a2->id)['ref_author_id'])->toBe($b->id);
});

it('fires no trashed or deleted event for a soft-deleting child that changes owner before the delete', function () {
    $parent = (new RefSoftParent)->storeWithSync(new Request, ['name' => 'P', 'children' => json_encode([['title' => 'one'], ['title' => 'two']])]);
    $other = (new RefSoftParent)->storeWithSync(new Request, ['name' => 'Q', 'children' => '[]']);
    $one = RefSoftChild::where('ref_soft_parent_id', $parent->id)->where('title', 'one')->first();
    $two = RefSoftChild::where('ref_soft_parent_id', $parent->id)->where('title', 'two')->first();
    $events = [];
    RefSoftChild::softDeleted(function (RefSoftChild $child) use (&$events) {
        $events[] = 'trashed '.$child->title;
    });
    RefSoftChild::deleted(function (RefSoftChild $child) use (&$events) {
        $events[] = 'deleted '.$child->title;
    });
    RefSoftChild::deleting(function (RefSoftChild $child) use ($two, $other) {
        if ((string) $child->id === (string) $two->id) {
            DB::connection('mongodb')->getCollection('ref_soft_children')
                ->updateOne(['_id' => new ObjectId($two->id)], ['$set' => ['ref_soft_parent_id' => $other->id]]);
        }
    });

    RefSoftParent::find($parent->id)->updateWithSync(new Request, ['name' => 'P', 'children' => json_encode([['id' => $one->id, 'title' => 'one']])]);

    expect($events)->toBe([]);
    expect(RefSoftChild::find($two->id)?->ref_soft_parent_id)->toBe($other->id);
});

/**
 * RefAuthor whose books accept ids chosen by the client for new children ('clientIds' => true).
 */
function guaranteesClientIdAuthor(): RefAuthor
{
    return new class extends RefAuthor
    {
        public function getMongoRelation(): array
        {
            $relations = parent::getMongoRelation();
            $relations['books']['clientIds'] = true;

            return $relations;
        }
    };
}

// Limit 2 – retries: a new child sent with an id chosen by the client is created once
it('creates a new child with the id chosen by the client, once, when the request is retried', function () {
    $model = guaranteesClientIdAuthor();
    $author = $model->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]']);
    $id = (string) new ObjectId;
    $request = ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => $id, 'title' => 'new']])];

    $model->newQuery()->find($author->id)->updateWithSync(new Request, $request);
    $model->newQuery()->find($author->id)->updateWithSync(new Request, $request);

    $books = RefBook::where('ref_author_id', $author->id)->get();
    expect($books)->toHaveCount(1)
        ->and((string) $books->first()->id)->toBe($id)
        ->and($books->first()->title)->toBe('new');
    expect(guaranteesRawBook($id)['_id'])->toBeInstanceOf(ObjectId::class);
});

it('creates the children of a new parent with the ids chosen by the client', function () {
    $id = (string) new ObjectId;

    $author = guaranteesClientIdAuthor()->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => $id, 'title' => 'first']])]);

    expect(guaranteesRawBook($id)['ref_author_id'])->toBe($author->id);
});

it('rejects a client id that another parent\'s child already holds, without writing it', function () {
    $model = guaranteesClientIdAuthor();
    $a = $model->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]']);
    $b = (new RefAuthor)->storeWithSync(new Request, ['name' => 'B', 'books' => json_encode([['title' => 'B1']]), 'profile' => '[]']);
    $b1 = RefBook::where('ref_author_id', $b->id)->first();

    expect(fn () => $model->newQuery()->find($a->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => (string) $b1->id, 'title' => 'stolen'],
    ])]))->toThrow(ReferencedConflictException::class, "A referenced document of relationship 'books' cannot be created: its id is already in use.");

    $raw = guaranteesRawBook((string) $b1->id);
    expect($raw['ref_author_id'])->toBe($b->id)->and($raw['title'])->toBe('B1');
});

it('applies a create as an update when a concurrent retry created the same child for the same parent first', function () {
    $model = guaranteesClientIdAuthor();
    $author = $model->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]']);
    $id = (string) new ObjectId;
    $created = [];
    RefBook::created(function (RefBook $book) use (&$created) {
        $created[] = (string) $book->id;
    });
    // the concurrent retry inserts the child between this request's plan and its insert
    RefBook::creating(function (RefBook $book) use ($id, $author) {
        if ((string) $book->id === $id && guaranteesRawBook($id) === null) {
            DB::connection('mongodb')->getCollection('ref_books')->insertOne(['_id' => new ObjectId($id), 'title' => 'first try', 'ref_author_id' => $author->id]);
        }
    });

    $model->newQuery()->find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => $id, 'title' => 'second try']])]);

    expect($created)->toBe([]);
    expect(RefBook::where('ref_author_id', $author->id)->pluck('title')->all())->toBe(['second try']);
});

it('rejects a client id that is not a valid key', function () {
    expect(fn () => guaranteesClientIdAuthor()->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => 'not-an-object-id', 'title' => 'x']])]))
        ->toThrow(InvalidRequestException::class, "Invalid id in relationship 'books': expected an ObjectId string.");
});

it('keeps rejecting unknown ids when the relationship does not accept client ids', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]']);

    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => (string) new ObjectId, 'title' => 'x']])]))
        ->toThrow(InvalidRequestException::class, "Referenced document not found in relationship 'books'.");
});

it('rejects a clientIds option that is not a boolean', function () {
    $author = new class extends RefAuthor
    {
        public function getMongoRelation(): array
        {
            $relations = parent::getMongoRelation();
            $relations['books']['clientIds'] = 'yes';

            return $relations;
        }
    };

    expect(fn () => $author->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => '[]']))
        ->toThrow(InvalidConfigurationException::class, "The clientIds option of relationship 'books' must be a boolean.");
});

it('rejects a client id that another parent\'s child takes between the plan and the insert', function () {
    $other = (new RefAuthor)->storeWithSync(new Request, ['name' => 'B', 'books' => '[]', 'profile' => '[]']);
    $id = (string) new ObjectId;
    RefBook::creating(function (RefBook $book) use ($id, $other) {
        if ((string) $book->id === $id && guaranteesRawBook($id) === null) {
            DB::connection('mongodb')->getCollection('ref_books')->insertOne(['_id' => new ObjectId($id), 'title' => 'theirs', 'ref_author_id' => $other->id]);
        }
    });

    expect(fn () => guaranteesClientIdAuthor()->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => $id, 'title' => 'mine']])]))
        ->toThrow(ReferencedConflictException::class, "A referenced document of relationship 'books' cannot be created: its id is already in use.");

    expect(guaranteesRawBook($id)['title'])->toBe('theirs');
});

it('rethrows a write error of a client-id insert that is not a duplicate key', function () {
    $db = DB::connection('mongodb')->getMongoDB();
    $db->dropCollection('ref_books');
    $db->createCollection('ref_books', ['validator' => ['title' => ['$ne' => 'rejected']]]);

    try {
        expect(fn () => guaranteesClientIdAuthor()->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => (string) new ObjectId, 'title' => 'rejected']])]))
            ->toThrow(BulkWriteException::class);
    } finally {
        $db->dropCollection('ref_books');
    }
});

/**
 * The stored revision of a book (null when the document has none).
 */
function guaranteesRevision(string $id): mixed
{
    return guaranteesRawBook($id)['_sync_revision'] ?? null;
}

// Limit 4 – optimistic concurrency: a child sent with the revision it was read at is written only at that revision
it('gives a child created through its parent revision 1 and increments it on every package write', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1']]), 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $author->id)->first();
    expect(guaranteesRevision($a1->id))->toBe(1)
        ->and($a1->_sync_revision)->toBe(1);

    RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['id' => $a1->id, 'title' => 'A1 v2']])]);
    expect(guaranteesRevision($a1->id))->toBe(2);

    // a direct write of the child counts too
    $book = RefBook::find($a1->id);
    $book->updateWithSync(new Request, ['title' => 'A1 v3']);
    expect(guaranteesRevision($a1->id))->toBe(3)
        ->and($book->_sync_revision)->toBe(3);
});

it('writes a child sent with its current revision and returns the incremented one', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1']]), 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $author->id)->first();

    $updated = RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, '_sync_revision' => 1, 'title' => 'A1 v2'],
    ])]);

    expect(guaranteesRawBook($a1->id)['title'])->toBe('A1 v2')
        ->and(guaranteesRevision($a1->id))->toBe(2)
        ->and($updated->books->first()->_sync_revision)->toBe(2);
});

it('rejects, before writing anything, a request that sends a child at a stale revision', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1'], ['title' => 'A2']]), 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $author->id)->where('title', 'A1')->first();
    $a2 = RefBook::where('ref_author_id', $author->id)->where('title', 'A2')->first();
    // request X writes A2 first: A2 is now at revision 2
    RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, 'title' => 'A1'], ['id' => $a2->id, '_sync_revision' => 1, 'title' => 'A2 by X'],
    ])]);

    // request Y read both at revision 1
    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A by Y', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, '_sync_revision' => 2, 'title' => 'A1 by Y'], ['id' => $a2->id, '_sync_revision' => 1, 'title' => 'A2 by Y'],
    ])]))->toThrow(ReferencedConflictException::class, "A referenced document of relationship 'books' was changed by another request: reload it and retry.");

    expect(RefAuthor::find($author->id)->name)->toBe('A')
        ->and(guaranteesRawBook($a1->id)['title'])->toBe('A1')
        ->and(guaranteesRawBook($a2->id)['title'])->toBe('A2 by X')
        ->and(guaranteesRevision($a2->id))->toBe(2);
});

it('rejects a child whose revision changes between the plan and the write, without an updated event', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1']]), 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $author->id)->first();
    $updated = [];
    RefBook::updated(function (RefBook $book) use (&$updated) {
        $updated[] = $book->title;
    });
    RefBook::saving(function (RefBook $book) use ($a1) {
        if ((string) $book->id === (string) $a1->id && $book->title === 'A1 v2') {
            DB::connection('mongodb')->getCollection('ref_books')
                ->updateOne(['_id' => new ObjectId($a1->id)], ['$set' => ['title' => 'concurrent'], '$inc' => ['_sync_revision' => 1]]);
        }
    });

    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, '_sync_revision' => 1, 'title' => 'A1 v2'],
    ])]))->toThrow(ReferencedConflictException::class, "A referenced document of relationship 'books' was changed by another request: reload it and retry.");

    expect($updated)->toBe([])
        ->and(guaranteesRawBook($a1->id)['title'])->toBe('concurrent');
});

it('treats a child stored without a revision as revision 0', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]']);
    $id = (string) new ObjectId;
    DB::connection('mongodb')->getCollection('ref_books')->insertOne(['_id' => new ObjectId($id), 'title' => 'legacy', 'ref_author_id' => $author->id]);

    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $id, '_sync_revision' => 1, 'title' => 'stale'],
    ])]))->toThrow(ReferencedConflictException::class);

    RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $id, '_sync_revision' => 0, 'title' => 'migrated'],
    ])]);

    expect(guaranteesRawBook($id)['title'])->toBe('migrated')
        ->and(guaranteesRevision($id))->toBe(1);
});

it('rejects a revision that is not a non-negative integer', function (mixed $revision) {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1']]), 'profile' => '[]']);
    $a1 = RefBook::where('ref_author_id', $author->id)->first();

    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([
        ['id' => $a1->id, '_sync_revision' => $revision, 'title' => 'x'],
    ])]))->toThrow(InvalidRequestException::class, "Invalid _sync_revision in relationship 'books': expected a non-negative integer.");
})->with([['1'], [-1], [1.5], [null]]);

it('ignores a revision sent with a new child', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1', '_sync_revision' => 7]]), 'profile' => '[]']);

    expect(RefBook::where('ref_author_id', $author->id)->first()->_sync_revision)->toBe(1);
});

it('does not advance the revision of a model whose plain save matched no document', function () {
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => json_encode([['title' => 'A1']]), 'profile' => '[]']);
    $book = RefBook::where('ref_author_id', $author->id)->first();
    DB::connection('mongodb')->getCollection('ref_books')->deleteOne(['_id' => new ObjectId($book->id)]);

    $book->title = 'gone';
    $book->save();

    expect($book->_sync_revision)->toBe(1)
        ->and(guaranteesRawBook($book->id))->toBeNull();
});
