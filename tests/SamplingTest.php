<?php

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Extensions\MongoCollection;
use OfflineAgency\MongoAutoSync\Helpers\RandomSampler;
use Tests\Models\SmpAfterQuery;
use Tests\Models\SmpBaseAfterQuery;
use Tests\Models\SmpCollated;
use Tests\Models\SmpCounted;
use Tests\Models\SmpCustomGet;
use Tests\Models\SmpCustomQuery;
use Tests\Models\SmpFirstOnly;
use Tests\Models\SmpItem;
use Tests\Models\SmpNote;
use Tests\Models\SmpOwner;
use Tests\Models\SmpPaged;
use Tests\Models\SmpPlain;
use Tests\Models\SmpSecond;

const SMP_COLLECTIONS = ['smp_items', 'smp_owners', 'smp_notes', 'smp_paged', 'smp_collated', 'smp_plain', 'smp_second', 'smp_after_query', 'smp_custom_get', 'smp_counted', 'smp_base_after_query', 'smp_first_only', 'smp_custom_query'];

beforeEach(function () {
    $mongodb = config('database.connections.mongodb');
    config()->set('database.connections.mongodb2', array_merge($mongodb, ['database' => $mongodb['database'].'_smp']));
    DB::purge('mongodb2');
    SmpItem::$tenant = null;
    foreach (SMP_COLLECTIONS as $collection) {
        DB::connection('mongodb')->getCollection($collection)->deleteMany([]);
    }
    DB::connection('mongodb2')->getCollection('smp_second')->deleteMany([]);
});

afterEach(function () {
    SmpItem::$tenant = null;
    SmpCounted::$shape = null;
    SmpCounted::$applied = 0;
});

/**
 * Seeds $count items, each with its own owner and one note.
 */
function smpSeedItems(int $count, string $tenant = 't1', int $from = 1): void
{
    for ($i = $from; $i < $from + $count; $i++) {
        $owner = SmpOwner::create(['name' => 'owner '.$i]);
        $item = SmpItem::create(['name' => 'item '.$i, 'tenant' => $tenant, 'owner_id' => $owner->id]);
        SmpNote::create(['item_id' => $item->id, 'body' => 'note of item '.$i]);
    }
}

/**
 * Runs $callback and returns the commands it sent through the connection.
 *
 * @return list<string>
 */
function smpCommands(callable $callback, string $connection = 'mongodb'): array
{
    $db = DB::connection($connection);
    $db->flushQueryLog();
    $db->enableQueryLog();
    try {
        $callback();
    } finally {
        $log = $db->getQueryLog();
        $db->disableQueryLog();
        $db->flushQueryLog();
    }

    return array_map(fn (array $entry) => (string) $entry['query'], $log);
}

/**
 * The raw content of the collections, to check that sampling writes nothing.
 *
 * @return array<string, mixed>
 */
function smpSnapshot(): array
{
    $snapshot = [];
    foreach (SMP_COLLECTIONS as $collection) {
        $snapshot[$collection] = DB::connection('mongodb')->getCollection($collection)
            ->find([], ['sort' => ['_id' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray();
    }

    return $snapshot;
}

/**
 * The number of owners whose id appears in the given command.
 */
function smpOwnersIn(string $command): int
{
    return SmpOwner::all()->filter(fn (SmpOwner $owner) => str_contains($command, (string) $owner->id))->count();
}

it('samples on the server and eager loads the default relations of the sampled models only', function (int $count) {
    smpSeedItems($count);

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpItem)->getRandom(3);
    });

    // one $sample aggregate, one read of the sampled documents, one eager query per relation of $with
    expect($commands)->toHaveCount(4)
        ->and($commands[0])->toContain('$sample')
        ->and(smpOwnersIn($commands[2]))->toBe(3)
        ->and($rows)->toBeInstanceOf(MongoCollection::class)
        ->and($rows)->toHaveCount(3)
        ->and($rows->pluck('id')->unique())->toHaveCount(3)
        ->and($rows->every(fn (SmpItem $row) => $row->relationLoaded('owner') && $row->relationLoaded('notes')))->toBeTrue();
})->with([10, 150]);

it('samples rows with getRandomRow with a bounded number of queries and eager loads $with', function () {
    smpSeedItems(30);

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpItem)->getRandomRow(2);
    });

    expect($commands)->toHaveCount(4)
        ->and($commands[0])->toContain('$sample')
        ->and(smpOwnersIn($commands[2]))->toBe(2)
        ->and($rows)->toBeInstanceOf(MongoCollection::class)
        ->and($rows)->toHaveCount(2)
        ->and($rows->every(fn (SmpItem $row) => $row->relationLoaded('owner') && $row->relationLoaded('notes')))->toBeTrue();
});

it('serialises the sampled models as the old path did', function () {
    smpSeedItems(8);
    $old = SmpItem::all()->keyBy('id');

    $rows = (new SmpItem)->getRandom(4);
    $row = (new SmpItem)->getRandomRow(1);
    $single = (new SmpItem)->getRandom(null);

    expect($rows->toJson())->toBe($old->only($rows->pluck('id')->all())->values()->toJson())
        ->and($rows->toArray())->toBe($old->only($rows->pluck('id')->all())->values()->toArray())
        ->and($row)->toBeInstanceOf(SmpItem::class)
        ->and($row->toArray())->toBe($old[$row->id]->toArray())
        ->and($row->toJson())->toBe($old[$row->id]->toJson())
        ->and($single)->toBeInstanceOf(SmpItem::class)
        ->and($single->toJson())->toBe($old[$single->id]->toJson());
});

it('does not change the persisted documents', function () {
    smpSeedItems(6);
    SmpItem::query()->first()->delete();
    $before = smpSnapshot();

    (new SmpItem)->getRandom(3);
    (new SmpItem)->getRandomRow(2);
    (new SmpItem)->getRandomRow(1);

    expect(smpSnapshot())->toEqual($before);
});

it('keeps the return types of getRandom', function () {
    expect(fn () => (new SmpPlain)->getRandom(null))->toThrow(InvalidArgumentException::class, 'You requested 1 items, but there are only 0 items available.')
        ->and((new SmpPlain)->getRandom(0))->toBeInstanceOf(MongoCollection::class)->toHaveCount(0)
        ->and((new SmpPlain)->getRandom(-2))->toBeInstanceOf(MongoCollection::class)->toHaveCount(0);

    SmpPlain::create(['name' => 'a']);
    SmpPlain::create(['name' => 'b']);
    SmpPlain::create(['name' => 'c']);
    SmpPlain::create(['name' => 'd']);

    expect((new SmpPlain)->getRandom())->toBeInstanceOf(MongoCollection::class)->toHaveCount(3)
        ->and((new SmpPlain)->getRandom(1))->toBeInstanceOf(MongoCollection::class)->toHaveCount(1)
        ->and((new SmpPlain)->getRandom(4)->pluck('name')->all())->toBe(['a', 'b', 'c', 'd'])
        ->and((new SmpPlain)->getRandom(null))->toBeInstanceOf(SmpPlain::class)
        ->and(fn () => (new SmpPlain)->getRandom(5))->toThrow(InvalidArgumentException::class, 'You requested 5 items, but there are only 4 items available.');
});

it('keeps the legacy path for a size that is not an integer', function () {
    SmpPlain::create(['name' => 'a']);
    SmpPlain::create(['name' => 'b']);
    SmpPlain::create(['name' => 'c']);

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpPlain)->getRandom(fn (Collection $all) => $all->count() - 1);
    });

    expect($rows)->toBeInstanceOf(MongoCollection::class)->toHaveCount(2)
        ->and($commands)->toHaveCount(1)
        ->and($commands[0])->not->toContain('$sample')
        ->and((new SmpPlain)->getRandom('2'))->toHaveCount(2);
});

it('excludes soft deleted rows unless the query includes them', function () {
    smpSeedItems(4);
    SmpItem::query()->orderBy('name')->take(2)->get()->each->delete();

    $live = SmpItem::all()->pluck('id')->sort()->values()->all();

    expect((new SmpItem)->getRandom(2)->pluck('id')->sort()->values()->all())->toBe($live)
        ->and((new SmpItem)->getRandomRow(2)->pluck('id')->sort()->values()->all())->toBe($live)
        ->and(fn () => (new SmpItem)->getRandom(3))->toThrow(InvalidArgumentException::class, 'You requested 3 items, but there are only 2 items available.')
        ->and(fn () => (new SmpItem)->getRandomRow(3))->toThrow(InvalidRequestException::class, 'You have requested a number of record bigger than the count collection record ( 2)')
        ->and(RandomSampler::sample(SmpItem::withTrashed(), 4))->toHaveCount(4)
        ->and(RandomSampler::sample(SmpItem::onlyTrashed(), 4)->pluck('id')->intersect($live))->toHaveCount(0);
});

it('samples the rows of the active tenant only', function () {
    smpSeedItems(3, 't1');
    smpSeedItems(3, 't2', 4);
    SmpItem::$tenant = 't2';

    expect((new SmpItem)->getRandom(3)->pluck('tenant')->unique()->all())->toBe(['t2'])
        ->and((new SmpItem)->getRandomRow(3)->pluck('tenant')->unique()->all())->toBe(['t2'])
        ->and(fn () => (new SmpItem)->getRandomRow(4))->toThrow(InvalidRequestException::class, '( 3)')
        ->and(fn () => (new SmpItem)->getRandom(4))->toThrow(InvalidArgumentException::class, 'only 3 items available');
});

it('samples inside the page of a scope that selects, sorts, skips and limits', function () {
    foreach (range(1, 6) as $rank) {
        SmpPaged::query()->getQuery()->insert(['name' => 'keep '.$rank, 'rank' => $rank, 'kind' => 'keep', 'secret' => 's']);
    }
    foreach (range(7, 9) as $rank) {
        SmpPaged::query()->getQuery()->insert(['name' => 'drop '.$rank, 'rank' => $rank, 'kind' => 'drop', 'secret' => 's']);
    }
    $old = SmpPaged::all();

    $rows = (new SmpPaged)->getRandom(3);
    $sampled = (new SmpPaged)->getRandomRow(3);
    $row = (new SmpPaged)->getRandomRow(1);

    expect($old->pluck('rank')->all())->toBe([5, 4, 3])
        // the page order of the old path (random() kept the order of all())
        ->and($rows->pluck('rank')->all())->toBe([5, 4, 3])
        ->and($rows->toArray())->toBe($old->toArray())
        ->and($sampled->pluck('rank')->sort()->values()->all())->toBe([3, 4, 5])
        ->and(array_keys($row->getAttributes()))->toEqualCanonicalizing(['id', 'name', 'rank'])
        ->and($row->rank)->toBeIn([3, 4, 5])
        ->and((new SmpPaged)->getRandom(2)->pluck('rank')->every(fn ($rank) => in_array($rank, [3, 4, 5], true)))->toBeTrue()
        ->and(fn () => (new SmpPaged)->getRandom(4))->toThrow(InvalidArgumentException::class, 'You requested 4 items, but there are only 3 items available.')
        ->and(fn () => (new SmpPaged)->getRandomRow(4))->toThrow(InvalidRequestException::class, 'You have requested a number of record bigger than the count collection record ( 3)');
});

it('samples with the collation of the scope', function () {
    foreach (['Alpha', 'ALPHA', 'beta'] as $name) {
        SmpCollated::query()->getQuery()->insert(['name' => $name]);
    }

    expect((new SmpCollated)->getRandom(2)->pluck('name')->sort()->values()->all())->toBe(['ALPHA', 'Alpha'])
        ->and((new SmpCollated)->getRandomRow(2)->pluck('name')->sort()->values()->all())->toBe(['ALPHA', 'Alpha'])
        ->and(fn () => (new SmpCollated)->getRandom(3))->toThrow(InvalidArgumentException::class, 'only 2 items available')
        ->and(fn () => (new SmpCollated)->getRandomRow(3))->toThrow(InvalidRequestException::class, '( 2)');
});

it('samples through the connection of the model', function () {
    DB::connection('mongodb')->getCollection('smp_second')->insertMany([['name' => 'default 1'], ['name' => 'default 2'], ['name' => 'default 3']]);
    SmpSecond::create(['name' => 'second 1']);
    SmpSecond::create(['name' => 'second 2']);

    $rows = null;
    $default = smpCommands(function () use (&$rows) {
        $second = smpCommands(function () use (&$rows) {
            $rows = (new SmpSecond)->getRandom(2);
        }, 'mongodb2');
        expect($second)->toHaveCount(2)->and($second[0])->toContain('$sample');
    });

    expect($default)->toBe([])
        ->and($rows->pluck('name')->sort()->values()->all())->toBe(['second 1', 'second 2'])
        ->and((new SmpSecond)->getRandomRow(2)->pluck('name')->sort()->values()->all())->toBe(['second 1', 'second 2'])
        ->and(fn () => (new SmpSecond)->getRandom(3))->toThrow(InvalidArgumentException::class, 'only 2 items available')
        ->and(fn () => (new SmpSecond)->getRandomRow(3))->toThrow(InvalidRequestException::class, '( 2)');
});

it('sees the documents written in the open transaction', function () {
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];
    if (! isset($hello['setName'])) {
        $this->markTestSkipped('Transactions need a replica set.');
    }

    $seen = [];
    try {
        DB::connection('mongodb')->transaction(function () use (&$seen) {
            SmpPlain::create(['name' => 'in transaction']);
            $seen = [
                (new SmpPlain)->getRandomRow(1)?->name,
                (new SmpPlain)->getRandom(1)->first()?->name,
                (new SmpPlain)->getRandom(null)->name,
            ];

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('roll back');
    }

    expect($seen)->toBe(['in transaction', 'in transaction', 'in transaction'])
        ->and(SmpPlain::count())->toBe(0);
});

it('keeps an ObjectId and a string id with the same text apart', function () {
    $hex = '6a00000000000000000000aa';
    DB::connection('mongodb')->getCollection('smp_plain')->insertMany([
        ['_id' => new ObjectId($hex), 'name' => 'object id'],
        ['_id' => $hex, 'name' => 'string id'],
        ['_id' => 7, 'name' => 'integer id'],
        ['_id' => '7', 'name' => 'numeric string id'],
    ]);
    $all = ['integer id', 'numeric string id', 'object id', 'string id'];

    expect((new SmpPlain)->getRandom(4)->pluck('name')->sort()->values()->all())->toBe($all)
        ->and((new SmpPlain)->getRandomRow(4)->pluck('name')->sort()->values()->all())->toBe($all)
        ->and(RandomSampler::sample(SmpPlain::query(), 4, [new ObjectId($hex), 7])->pluck('name')->sort()->values()->all())->toBe(['numeric string id', 'string id'])
        ->and(RandomSampler::sample(SmpPlain::query(), 4, [$hex, '7'])->pluck('name')->sort()->values()->all())->toBe(['integer id', 'object id'])
        // the fallback path (an option the aggregate command rejects) tells them apart too
        ->and(RandomSampler::sample(SmpPlain::query()->options(['noCursorTimeout' => true]), 4, [new ObjectId($hex), 7])->pluck('name')->sort()->values()->all())->toBe(['numeric string id', 'string id'])
        ->and(fn () => (new SmpPlain)->getRandom(5))->toThrow(InvalidArgumentException::class, 'only 4 items available');
});

it('falls back to reading the scoped rows for a query the aggregation cannot run', function (Closure $query, int $expected) {
    foreach (['a', 'b', 'b', 'c'] as $rank => $name) {
        SmpPlain::create(['name' => $name, 'rank' => $rank]);
    }

    $rows = null;
    $commands = smpCommands(function () use ($query, &$rows) {
        $rows = RandomSampler::sample($query(), 5);
    });

    expect($rows)->toBeInstanceOf(MongoCollection::class)->toHaveCount($expected)
        ->and($commands)->toHaveCount(1)
        ->and($commands[0])->not->toContain('$sample')
        ->and(RandomSampler::sample($query(), 1))->toHaveCount(1);
})->with([
    'natural order' => [fn () => SmpPlain::query()->where('rank', '>', 0)->orderBy('$natural', 'desc'), 3],
    'find-only option' => [fn () => SmpPlain::query()->where('rank', '>', 0)->options(['noCursorTimeout' => true]), 3],
    '$where operator' => [fn () => SmpPlain::query()->whereRaw(['$where' => 'this.rank > 1']), 2],
    'group by' => [fn () => SmpPlain::query()->groupBy('name'), 3],
]);

it('applies the after query callbacks of the query as get() does', function () {
    foreach (range(1, 10) as $rank) {
        SmpPlain::create(['name' => 'row '.$rank, 'rank' => $rank, 'kept' => in_array($rank, [4, 9], true)]);
    }
    $query = fn () => SmpPlain::query()->afterQuery(fn ($models) => $models->filter(fn ($model) => $model->kept === true)->values());

    $rows = null;
    $commands = smpCommands(function () use ($query, &$rows) {
        $rows = RandomSampler::sample($query(), 2);
    });

    // the callback runs on the results of get(): the query is read in full and the sample taken among what it keeps
    expect($query()->get()->pluck('rank')->all())->toBe([4, 9])
        ->and($rows->pluck('rank')->sort()->values()->all())->toBe([4, 9])
        ->and($commands)->toHaveCount(1)
        ->and($commands[0])->not->toContain('$sample')
        ->and(RandomSampler::sample($query(), 3))->toHaveCount(2)
        ->and(RandomSampler::sample($query(), 1)->pluck('rank')->all())->toBeIn([[4], [9]]);
});

it('ignores the after query callbacks of global scopes as get() does', function () {
    foreach (range(1, 10) as $rank) {
        SmpAfterQuery::create(['name' => 'row '.$rank, 'rank' => $rank, 'kept' => in_array($rank, [4, 9], true)]);
    }

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpAfterQuery)->getRandom(10);
    });

    // Eloquent's get() runs only the callbacks of the builder it is called on, not those its global scopes add
    expect(SmpAfterQuery::all())->toHaveCount(10)
        ->and($rows->pluck('rank')->all())->toBe(range(1, 10))
        ->and($commands)->toHaveCount(2)
        ->and($commands[0])->toContain('$sample')
        ->and((new SmpAfterQuery)->getRandomRow(10))->toHaveCount(10);
});

it('reads the query in full when its builder overrides how get() reads the results', function () {
    foreach (range(1, 10) as $rank) {
        SmpCustomGet::create(['name' => 'row '.$rank, 'rank' => $rank, 'kept' => in_array($rank, [4, 9], true)]);
    }

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpCustomGet)->getRandom(2);
    });

    expect($rows->pluck('rank')->sort()->values()->all())->toBe([4, 9])
        ->and($commands)->toHaveCount(1)
        ->and($commands[0])->not->toContain('$sample')
        ->and((new SmpCustomGet)->getRandomRow(2)->pluck('rank')->sort()->values()->all())->toBe([4, 9])
        ->and(fn () => (new SmpCustomGet)->getRandom(3))->toThrow(InvalidArgumentException::class, 'only 2 items available');
});

it('applies the before query callbacks once', function () {
    foreach (range(1, 5) as $rank) {
        SmpPlain::create(['name' => 'row '.$rank, 'rank' => $rank]);
    }
    $query = fn () => SmpPlain::query()->orderBy('rank')->beforeQuery(fn ($base) => $base->skip(1)->limit(2));

    $rows = null;
    $commands = smpCommands(function () use ($query, &$rows) {
        $rows = RandomSampler::sample($query(), 2);
    });

    expect($query()->get()->pluck('rank')->all())->toBe([2, 3])
        ->and($rows->pluck('rank')->all())->toBe([2, 3])
        ->and($commands)->toHaveCount(2)
        ->and($commands[0])->toContain('$sample');
});

it('keeps the page of skip and limit given as query options', function () {
    foreach (range(1, 5) as $rank) {
        SmpPlain::create(['name' => 'row '.$rank, 'rank' => $rank]);
    }

    expect(RandomSampler::sample(SmpPlain::query()->orderBy('rank')->options(['skip' => 1, 'limit' => 2]), 3)->pluck('rank')->all())->toBe([2, 3])
        ->and(RandomSampler::sample(SmpPlain::query()->orderBy('rank', 'desc')->options(['limit' => -2]), 3)->pluck('rank')->all())->toBe([5, 4]);
});

it('fails as get() does for a skip or limit option that is not an integer', function () {
    SmpPlain::create(['name' => 'row', 'rank' => 1]);
    $query = fn () => SmpPlain::query()->options(['limit' => '1']);

    $expected = null;
    try {
        $query()->get();
    } catch (Throwable $exception) {
        $expected = $exception;
    }

    expect($expected)->not->toBeNull()
        ->and(fn () => RandomSampler::sample($query(), 1))->toThrow(get_class($expected), $expected->getMessage());
});

it('matches the sampled string ids exactly under a case insensitive collation', function () {
    DB::connection('mongodb')->getCollection('smp_plain')->insertMany([
        ['_id' => 'alpha', 'rank' => 1],
        ['_id' => 'ALPHA', 'rank' => 2],
        ['_id' => 'beta', 'rank' => 3],
    ]);
    $caseless = fn () => SmpPlain::query()->options(['collation' => ['locale' => 'en', 'strength' => 2]]);

    // the page holds only 'alpha': 'ALPHA' is equal to it under the collation, but it is another document
    $page = RandomSampler::sample($caseless()->orderBy('rank')->limit(1), 1);
    $rounds = collect(range(1, 10))->map(fn () => RandomSampler::sample($caseless(), 1)->pluck('rank')->all());

    expect($page->pluck('rank')->all())->toBe([1])
        ->and($rounds->every(fn (array $ranks) => count($ranks) === 1))->toBeTrue()
        ->and(RandomSampler::sample($caseless(), 3)->pluck('rank')->sort()->values()->all())->toBe([1, 2, 3])
        // the exclusion of a string id keeps its other-case twin
        ->and(RandomSampler::sample($caseless(), 3, ['alpha'])->pluck('rank')->sort()->values()->all())->toBe([2, 3])
        ->and(RandomSampler::sample($caseless(), 3, ['ALPHA', 'beta'])->pluck('rank')->all())->toBe([1]);

    // the pattern quotes the id: a dot or a bracket is not a wildcard, a line break does not end the match
    DB::connection('mongodb')->getCollection('smp_plain')->deleteMany([]);
    DB::connection('mongodb')->getCollection('smp_plain')->insertMany([
        ['_id' => 'a.c[1]', 'rank' => 1],
        ['_id' => 'abc1', 'rank' => 2],
        ['_id' => "a.c[1]\n", 'rank' => 3],
    ]);

    expect(RandomSampler::sample($caseless(), 3, ['a.c[1]'])->pluck('rank')->sort()->values()->all())->toBe([2, 3])
        ->and(RandomSampler::sample($caseless()->orderBy('rank')->limit(1), 1)->pluck('rank')->all())->toBe([1]);
});

it('runs the before query callbacks once on every path', function (Closure $shape, bool $sampled) {
    foreach (range(1, 4) as $rank) {
        SmpPlain::create(['name' => 'row '.$rank, 'rank' => $rank]);
    }
    $calls = 0;
    $query = $shape(SmpPlain::query())->beforeQuery(function () use (&$calls) {
        $calls++;
    });

    $rows = null;
    $commands = smpCommands(function () use ($query, &$rows) {
        $rows = RandomSampler::sample($query, 2);
    });

    expect($calls)->toBe(1)
        ->and($rows)->toHaveCount(2)
        ->and(str_contains($commands[0], '$sample'))->toBe($sampled);
})->with([
    'sampled' => [fn ($query) => $query, true],
    'unsupported option' => [fn ($query) => $query->options(['noCursorTimeout' => true]), false],
    'group by' => [fn ($query) => $query->groupBy('name'), false],
    '$where filter' => [fn ($query) => $query->whereRaw(['$where' => 'this.rank > 0']), false],
    'after query callback' => [fn ($query) => $query->afterQuery(fn ($models) => $models), false],
]);

it('applies the global scopes once on every path', function (?Closure $shape, bool $sampled) {
    foreach (range(1, 4) as $rank) {
        SmpCounted::create(['name' => 'row '.$rank, 'rank' => $rank]);
    }
    SmpCounted::$shape = $shape;

    try {
        SmpCounted::$applied = 0;
        $commands = smpCommands(fn () => expect((new SmpCounted)->getRandom(2))->toHaveCount(2));
        $random = SmpCounted::$applied;

        SmpCounted::$applied = 0;
        expect((new SmpCounted)->getRandomRow(2))->toHaveCount(2);
        $row = SmpCounted::$applied;
    } finally {
        SmpCounted::$shape = null;
    }

    expect([$random, $row])->toBe([1, 1])
        ->and(str_contains($commands[0], '$sample'))->toBe($sampled);
})->with([
    'sampled' => [null, true],
    'unsupported option' => [fn ($builder) => $builder->getQuery()->options(['noCursorTimeout' => true]), false],
    '$where filter' => [fn ($builder) => $builder->whereRaw(['$where' => 'this.rank > 0']), false],
]);

/**
 * The pipeline of a logged aggregate command.
 *
 * @return list<array<string, mixed>>
 */
function smpPipeline(string $command): array
{
    $decoded = Document::fromJSON($command)->toPHP(['root' => 'array', 'document' => 'array', 'array' => 'array']);

    return $decoded['pipeline'];
}

it('starts the pipeline with $sample when the query has no filter, page or exclusion', function () {
    DB::connection('mongodb')->getCollection('smp_plain')->insertMany(array_map(fn ($rank) => ['rank' => $rank], range(1, 400)));

    $plain = smpCommands(fn () => expect((new SmpPlain)->getRandom(3))->toHaveCount(3));
    $filtered = smpCommands(fn () => expect(RandomSampler::sample(SmpPlain::query()->where('rank', '>', 10)->orderBy('rank')->limit(50), 2))->toHaveCount(2));
    $excluding = smpCommands(fn () => expect(RandomSampler::sample(SmpPlain::query(), 2, [7]))->toHaveCount(2));

    $pipeline = smpPipeline($plain[0]);
    $explain = DB::connection('mongodb')->getMongoDB()->command([
        'explain' => ['aggregate' => 'smp_plain', 'pipeline' => $pipeline, 'cursor' => new stdClass],
        'verbosity' => 'queryPlanner',
    ])->toArray()[0];

    // the first stage $sample of a small sample reads a random cursor instead of scanning the collection
    expect(array_map(fn (array $stage) => array_key_first($stage), $pipeline))->toBe(['$sample', '$project'])
        ->and($pipeline[1])->toBe(['$project' => ['_id' => 1]])
        ->and(json_encode(Document::fromPHP($explain)->toPHP(['root' => 'array', 'document' => 'array', 'array' => 'array'])))->toContain('sampleFromRandomCursor')
        ->and(array_map(fn (array $stage) => array_key_first($stage), smpPipeline($filtered[0])))->toBe(['$match', '$sort', '$limit', '$sample', '$project'])
        ->and(array_map(fn (array $stage) => array_key_first($stage), smpPipeline($excluding[0])))->toBe(['$match', '$sample', '$project']);
});

it('samples as get() reads when the query builder has after query callbacks', function () {
    foreach (range(1, 10) as $rank) {
        SmpBaseAfterQuery::create(['name' => 'row '.$rank, 'rank' => $rank, 'kept' => in_array($rank, [4, 9], true)]);
        SmpPlain::create(['name' => 'row '.$rank, 'rank' => $rank, 'kept' => in_array($rank, [4, 9], true)]);
    }
    $keep = fn ($rows) => $rows->filter(fn ($row) => ($row['kept'] ?? false) === true)->values();
    $plain = function () use ($keep) {
        $query = SmpPlain::query();
        $query->getQuery()->afterQuery($keep);

        return $query;
    };

    // laravel-mongodb's query builder get() (5.12 and 5.13) never runs the after query callbacks of the query
    // builder, so Eloquent's get() returns every document: the sample is taken among the same documents
    $all = SmpBaseAfterQuery::all();
    $read = $plain()->get();

    expect($all)->toHaveCount(10)
        ->and($read)->toHaveCount(10)
        ->and((new SmpBaseAfterQuery)->getRandom(10)->pluck('rank')->all())->toBe($all->pluck('rank')->all())
        ->and((new SmpBaseAfterQuery)->getRandomRow(10))->toHaveCount(10)
        ->and(RandomSampler::sample($plain(), 10)->pluck('rank')->all())->toBe($read->pluck('rank')->all())
        ->and((new SmpBaseAfterQuery)->getRandom(1))->toHaveCount(1);
});

it('reads in full when the model reshapes its collection', function () {
    foreach (range(1, 10) as $rank) {
        SmpFirstOnly::create(['name' => 'row '.$rank, 'rank' => $rank]);
    }
    $first = SmpFirstOnly::all();

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpFirstOnly)->getRandom(1);
    });

    // 3.x sampled the collection all() returns: here only its first model
    expect($first->pluck('rank')->all())->toBe([1])
        ->and($rows->pluck('rank')->all())->toBe([1])
        ->and($commands)->toHaveCount(1)
        ->and($commands[0])->not->toContain('$sample')
        ->and((new SmpFirstOnly)->getRandomRow(1)->rank)->toBe(1)
        ->and(fn () => (new SmpFirstOnly)->getRandom(2))->toThrow(InvalidArgumentException::class, 'You requested 2 items, but there are only 1 items available.');
});

it('reads in full when the model uses its own query builder class', function () {
    foreach (range(1, 10) as $rank) {
        SmpCustomQuery::create(['name' => 'row '.$rank, 'rank' => $rank, 'kept' => in_array($rank, [4, 9], true)]);
    }

    $rows = null;
    $commands = smpCommands(function () use (&$rows) {
        $rows = (new SmpCustomQuery)->getRandom(2);
    });

    expect(SmpCustomQuery::all()->pluck('rank')->all())->toBe([4, 9])
        ->and($rows->pluck('rank')->all())->toBe([4, 9])
        ->and($commands)->toHaveCount(1)
        ->and($commands[0])->not->toContain('$sample')
        ->and((new SmpCustomQuery)->getRandomRow(2)->pluck('rank')->sort()->values()->all())->toBe([4, 9])
        ->and(fn () => (new SmpCustomQuery)->getRandom(3))->toThrow(InvalidArgumentException::class, 'only 2 items available');
});
