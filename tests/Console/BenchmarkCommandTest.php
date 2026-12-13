<?php

use Illuminate\Support\Facades\Artisan;
use OfflineAgency\MongoAutoSync\Console\BenchmarkCommand;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Models\Navigation;

use function Termwind\renderUsing;

beforeEach(function () {
    Navigation::truncate();
});

afterEach(function () {
    Navigation::truncate();
});

/**
 * @param  array<string, mixed>  $parameters
 * @return array{0: int, 1: string}
 */
function runBenchmark(array $parameters): array
{
    $rendered = new BufferedOutput;
    renderUsing($rendered);

    try {
        $exitCode = Artisan::call('mongo-sync:benchmark', $parameters);
    } finally {
        renderUsing(null);
    }

    return [$exitCode, Artisan::output().$rendered->fetch()];
}

test('runs with the smallest iteration count', function () {
    [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 1]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Insert')->toContain('Read')->toContain('Update')->toContain('Delete');
});

test('never reads, updates or deletes documents it did not insert', function () {
    $existing = collect(range(1, 3))->map(function (int $i) {
        $navigation = new Navigation;
        $navigation->code = "existing-$i";
        $navigation->save();

        return $navigation->fresh();
    });

    [$exitCode] = runBenchmark(['model' => Navigation::class, 'count' => 2]);

    expect($exitCode)->toBe(0)
        ->and(Navigation::count())->toBe(3);

    foreach ($existing as $before) {
        $after = Navigation::find($before->getKey());

        expect($after)->not->toBeNull()
            ->and($after->code)->toBe($before->code)
            ->and($after->updated_at?->getTimestampMs())->toBe($before->updated_at?->getTimestampMs());
    }
});

test('removes the documents it inserted even when an operation fails', function () {
    Navigation::updating(function () {
        throw new RuntimeException('update failed');
    });

    try {
        expect(fn () => runBenchmark(['model' => Navigation::class, 'count' => 2]))
            ->toThrow(RuntimeException::class, 'update failed');
    } finally {
        Navigation::flushEventListeners();
    }

    expect(Navigation::count())->toBe(0);
});

test('refuses to run outside the local and testing environments', function () {
    app()->detectEnvironment(fn () => 'production');

    [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 1]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('--force')
        ->and(Navigation::count())->toBe(0);
});

test('runs outside the local and testing environments with --force', function () {
    app()->detectEnvironment(fn () => 'production');

    [$exitCode] = runBenchmark(['model' => Navigation::class, 'count' => 1, '--force' => true]);

    expect($exitCode)->toBe(0)
        ->and(Navigation::count())->toBe(0);
});

test('rejects an iteration count below one', function () {
    [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 0]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('at least 1')
        ->and(Navigation::count())->toBe(0);
});

test('labels the run as a CRUD diagnostic and points to the comparative benchmark', function () {
    [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 1]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('CRUD diagnostic of Tests\Models\Navigation: 1 documents, with only the fields the model sets on save() (no payload).')
        ->and($output)->toContain('it is not a comparative benchmark (see offline-agency/laravel-mongodb-blog)')
        ->and($output)->toContain('Avg per operation (ms)');
});

test('reports the batched read per query, not per document', function () {
    [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 251]);

    // 251 documents are read with 2 queries (250 + 1): the read row counts 2 operations
    expect($exitCode)->toBe(0)
        ->and(preg_match('/Read \(batched\)\s*\|\s*2\s/', $output))->toBe(1)
        ->and(preg_match('/Insert\s*\|\s*251\s/', $output))->toBe(1)
        ->and(preg_match('/Update\s*\|\s*251\s/', $output))->toBe(1)
        ->and($output)->toContain('Read (batched): one query per chunk of up to 250 documents; its average is per query, not per document.')
        ->and(Navigation::count())->toBe(0);
});

test('computes the average of each operation over the operations it timed', function () {
    $rows = BenchmarkCommand::rows(['Insert' => 100.0, 'Read' => 10.0, 'Update' => 50.0], ['Insert' => 4, 'Read' => 2, 'Update' => 0]);

    expect($rows)->toBe([
        ['Insert', 4, 100.0, 25.0],
        ['Read (batched)', 2, 10.0, 5.0],
        ['Update', 0, 50.0, null],
    ]);
});

test('stores a filler payload of the requested size in each inserted document', function () {
    $sizes = [];
    Navigation::created(function (Navigation $navigation) use (&$sizes) {
        $sizes[] = strlen((string) $navigation->getAttributes()['benchmark_payload']);
    });

    try {
        [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 3, '--payload' => '64']);
    } finally {
        Navigation::flushEventListeners();
    }

    expect($exitCode)->toBe(0)
        ->and($sizes)->toBe([64, 64, 64])
        ->and($output)->toContain('3 documents, each with a 64-byte benchmark_payload field')
        ->and(Navigation::count())->toBe(0);
});

test('rejects an invalid payload size before writing', function (string $payload) {
    [$exitCode, $output] = runBenchmark(['model' => Navigation::class, 'count' => 1, '--payload' => $payload]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('The --payload option must be a number of bytes between 0 and 1048576.')
        ->and(Navigation::count())->toBe(0);
})->with(['-1', 'big', '1048577']);
