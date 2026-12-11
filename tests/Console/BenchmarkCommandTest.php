<?php

use Illuminate\Support\Facades\Artisan;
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
