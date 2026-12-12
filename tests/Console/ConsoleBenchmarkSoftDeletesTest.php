<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Models\Soft;

use function Termwind\renderUsing;

/** Every document of the collection, soft-deleted ones included (no global scope). */
function consoleSoftRawCount(): int
{
    return DB::connection('mongodb')->table('soft')->count();
}

beforeEach(function () {
    DB::connection('mongodb')->table('soft')->delete();
});

afterEach(function () {
    DB::connection('mongodb')->table('soft')->delete();
});

/**
 * @param  array<string, mixed>  $parameters
 */
function consoleRunSoftBenchmark(array $parameters): int
{
    $rendered = new BufferedOutput;
    renderUsing($rendered);

    try {
        return Artisan::call('mongo-sync:benchmark', $parameters);
    } finally {
        renderUsing(null);
    }
}

test('benchmark on a SoftDeletes model leaves no document behind', function () {
    expect(consoleRunSoftBenchmark(['model' => Soft::class, 'count' => 3]))->toBe(0);

    // delete() on a SoftDeletes model only sets deleted_at: the command must physically remove its own documents
    expect(consoleSoftRawCount())->toBe(0);
});

test('benchmark on a SoftDeletes model keeps pre-existing documents, trashed ones included', function () {
    $alive = Soft::create(['name' => 'alive']);
    $trashed = Soft::create(['name' => 'trashed']);
    $trashed->delete();
    $trashedAt = Soft::withTrashed()->find($trashed->getKey())?->deleted_at?->getTimestampMs();

    expect(consoleRunSoftBenchmark(['model' => Soft::class, 'count' => 2]))->toBe(0);

    expect(consoleSoftRawCount())->toBe(2)
        ->and(Soft::find($alive->getKey()))->not->toBeNull()
        ->and(Soft::find($alive->getKey())?->deleted_at)->toBeNull()
        ->and(Soft::withTrashed()->find($trashed->getKey())?->deleted_at?->getTimestampMs())->toBe($trashedAt);
});

test('benchmark on a SoftDeletes model removes its documents even when an operation fails', function () {
    Soft::updating(function () {
        throw new RuntimeException('update failed');
    });

    try {
        expect(fn () => consoleRunSoftBenchmark(['model' => Soft::class, 'count' => 2]))
            ->toThrow(RuntimeException::class, 'update failed');
    } finally {
        Soft::flushEventListeners();
    }

    expect(consoleSoftRawCount())->toBe(0);
});

test('benchmark on a SoftDeletes model removes its documents when the measured delete fails halfway', function () {
    $deleted = 0;
    Soft::deleting(function () use (&$deleted) {
        if (++$deleted === 2) {
            throw new RuntimeException('delete failed');
        }
    });

    try {
        expect(fn () => consoleRunSoftBenchmark(['model' => Soft::class, 'count' => 3]))
            ->toThrow(RuntimeException::class, 'delete failed');
    } finally {
        Soft::flushEventListeners();
    }

    // one document was soft-deleted by the measured delete: the cleanup must also see it
    expect(consoleSoftRawCount())->toBe(0);
});
