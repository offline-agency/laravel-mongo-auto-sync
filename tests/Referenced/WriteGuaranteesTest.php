<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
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
