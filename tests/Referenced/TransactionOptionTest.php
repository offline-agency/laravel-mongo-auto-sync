<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Exception\Exception as DriverException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use Tests\Models\RefAuthor;
use Tests\Models\RefBook;

beforeEach(function () {
    DB::table('ref_authors')->truncate();
    DB::table('ref_books')->truncate();
});

function transactionOptionReplicaSet(): bool
{
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];

    return isset($hello['setName']);
}

function transactionOptionRequireReplicaSet(): void
{
    if (! transactionOptionReplicaSet()) {
        test()->markTestSkipped('Transactions need a replica set (set MONGO_PORT to the rs0 member, see docs/compatibility/test-matrix.md).');
    }
}

function transactionOptionRequireStandalone(): void
{
    if (transactionOptionReplicaSet()) {
        test()->markTestSkipped('Checks the error a standalone server returns for a transaction.');
    }
}

/**
 * The message of the MongoDB driver error $operation throws.
 */
function transactionOptionDriverError(callable $operation): string
{
    try {
        $operation();
    } catch (DriverException $exception) {
        return $exception->getMessage();
    }

    throw new LogicException('No MongoDB driver error was thrown.');
}

/**
 * Make the insert of the book titled $title fail.
 */
function transactionOptionFailOn(string $title): void
{
    RefBook::creating(function (RefBook $book) use ($title) {
        if ($book->title === $title) {
            throw new RuntimeException("insert of {$title} failed");
        }
    });
}

it('rejects a transaction option that is not a boolean', function () {
    expect(fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]'], ['transaction' => 'yes']))
        ->toThrow(InvalidConfigurationException::class, 'The transaction option must be a boolean.');
    expect(DB::table('ref_authors')->count())->toBe(0);
});

it('rejects the transaction option on a model whose connection is not MongoDB', function () {
    $model = new class extends RefAuthor
    {
        protected $connection = 'testing';
    };

    expect(fn () => $model->storeWithSync(new Request, ['name' => 'A', 'books' => '[]', 'profile' => '[]'], ['transaction' => true]))
        ->toThrow(InvalidConfigurationException::class, 'The transaction option needs a MongoDB connection.');
});

it('leaves the writes done before a failure in place without the transaction option', function () {
    transactionOptionFailOn('B2');

    expect(fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1'], ['title' => 'B2']])]))
        ->toThrow(RuntimeException::class, 'insert of B2 failed');

    expect(DB::table('ref_authors')->count())->toBe(1)
        ->and(RefBook::pluck('title')->all())->toBe(['B1']);
});

// Limit 3 – opt-in transaction around the parent and its children
it('rolls back the parent and every child of a failed storeWithSync with the transaction option', function () {
    transactionOptionRequireReplicaSet();
    transactionOptionFailOn('B2');

    expect(fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1'], ['title' => 'B2']])], ['transaction' => true]))
        ->toThrow(RuntimeException::class, 'insert of B2 failed');

    expect(DB::table('ref_authors')->count())->toBe(0)
        ->and(DB::table('ref_books')->count())->toBe(0);
});

it('commits the parent and its children together with the transaction option', function () {
    transactionOptionRequireReplicaSet();

    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1'], ['title' => 'B2']])], ['transaction' => true]);

    expect($author->exists)->toBeTrue()
        ->and(RefBook::where('ref_author_id', $author->id)->orderBy('title')->pluck('title')->all())->toBe(['B1', 'B2']);
});

it('rolls back the parent and the children of a failed updateWithSync with the transaction option', function () {
    transactionOptionRequireReplicaSet();
    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1']])]);
    $b1 = RefBook::where('ref_author_id', $author->id)->first();
    transactionOptionFailOn('B3');

    expect(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A v2', 'profile' => '[]', 'books' => json_encode([
        ['id' => (string) $b1->id, 'title' => 'B1 v2'], ['title' => 'B2'], ['title' => 'B3'],
    ])], ['transaction' => true]))->toThrow(RuntimeException::class, 'insert of B3 failed');

    expect(RefAuthor::find($author->id)->name)->toBe('A')
        ->and(RefBook::where('ref_author_id', $author->id)->pluck('title')->all())->toBe(['B1']);
});

it('rolls back the parent delete when deleting a child fails in destroyWithSync with the transaction option', function () {
    transactionOptionRequireReplicaSet();
    $model = new class extends RefAuthor
    {
        public function getMongoRelation(): array
        {
            $relations = parent::getMongoRelation();
            $relations['books']['onParentDelete'] = 'delete';

            return $relations;
        }
    };
    $author = $model->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1'], ['title' => 'B2']])]);
    RefBook::deleting(function (RefBook $book) {
        if ($book->title === 'B2') {
            throw new RuntimeException('delete of B2 failed');
        }
    });

    expect(fn () => $model->newQuery()->find($author->id)->destroyWithSync(true, ['transaction' => true]))
        ->toThrow(RuntimeException::class, 'delete of B2 failed');

    expect(DB::table('ref_authors')->count())->toBe(1)
        ->and(RefBook::where('ref_author_id', $author->id)->count())->toBe(2);
});

it('retries the whole write on a transient transaction error, from the state it started with', function () {
    transactionOptionRequireReplicaSet();
    $failures = 1;
    RefBook::creating(function () use (&$failures) {
        if ($failures-- > 0) {
            $error = new CommandException('write conflict');
            (new ReflectionProperty($error, 'errorLabels'))->setValue($error, ['TransientTransactionError']);

            throw $error;
        }
    });

    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1']])], ['transaction' => true]);

    expect(DB::table('ref_authors')->count())->toBe(1)
        ->and(RefBook::where('ref_author_id', $author->id)->pluck('title')->all())->toBe(['B1']);
});

it('joins the transaction the caller already opened', function () {
    transactionOptionRequireReplicaSet();

    try {
        DB::connection('mongodb')->transaction(function () {
            (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1']])], ['transaction' => true]);

            throw new RuntimeException('caller rollback');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('ref_authors')->count())->toBe(0)
        ->and(DB::table('ref_books')->count())->toBe(0);
});

it('reports the server error instead of writing without a transaction on a standalone server', function () {
    transactionOptionRequireStandalone();

    expect(transactionOptionDriverError(fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1']])], ['transaction' => true])))->toContain('replica set');
    expect(transactionOptionDriverError(fn () => DB::connection('mongodb')->transaction(fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => '[]'], ['transaction' => true]))))->toContain('replica set');

    expect(DB::table('ref_authors')->count())->toBe(0)
        ->and(DB::table('ref_books')->count())->toBe(0);

    $author = (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => '[]']);
    expect(transactionOptionDriverError(fn () => RefAuthor::find($author->id)->updateWithSync(new Request, ['name' => 'A v2', 'profile' => '[]', 'books' => '[]'], ['transaction' => true])))->toContain('replica set');
    expect(transactionOptionDriverError(fn () => RefAuthor::find($author->id)->destroyWithSync(true, ['transaction' => true])))->toContain('replica set');
    expect(RefAuthor::find($author->id)?->name)->toBe('A');
});

it('still opens a transaction after an earlier transaction failed', function () {
    transactionOptionRequireReplicaSet();
    transactionOptionFailOn('B2');
    $store = fn () => (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1'], ['title' => 'B2']])], ['transaction' => true]);

    expect($store)->toThrow(RuntimeException::class, 'insert of B2 failed');
    expect($store)->toThrow(RuntimeException::class, 'insert of B2 failed');

    expect(DB::table('ref_authors')->count())->toBe(0)
        ->and(DB::table('ref_books')->count())->toBe(0);
});

it('joins a transaction the caller started with beginTransaction()', function () {
    $connection = DB::connection('mongodb');
    $connection->beginTransaction();
    $error = null;

    try {
        (new RefAuthor)->storeWithSync(new Request, ['name' => 'A', 'profile' => '[]', 'books' => json_encode([['title' => 'B1']])], ['transaction' => true]);
    } catch (DriverException $exception) {
        $error = $exception->getMessage();
    } finally {
        $connection->rollBack();
    }

    // a replica set writes inside the caller's transaction (rolled back above); a standalone server refuses it
    transactionOptionReplicaSet() ? expect($error)->toBeNull() : expect($error)->toContain('replica set');
    expect(DB::table('ref_authors')->count())->toBe(0)
        ->and(DB::table('ref_books')->count())->toBe(0);
});
