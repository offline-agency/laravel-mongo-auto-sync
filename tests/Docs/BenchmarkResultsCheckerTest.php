<?php

use Tests\Docs\Support\BenchmarkResultsChecker;

/*
 * The benchmark-results checker on small fixtures (tests/Docs/fixtures/benchmark), independent of the real
 * README.md / BENCHMARK.md.
 */

/**
 * @return array{errors: list<string>, pending: bool, blocks: int, values: int}
 */
function docsCheckBenchmarkFixture(string $file, string $block = 'benchmark-results'): array
{
    $root = __DIR__.'/fixtures/benchmark';

    return (new BenchmarkResultsChecker($root))->check((string) file_get_contents($root.'/'.$file), $block, $file);
}

test('values traceable to the referenced JSON pass, fenced code is ignored', function () {
    expect(docsCheckBenchmarkFixture('README.md', 'benchmark-summary'))
        ->toBe(['errors' => [], 'pending' => false, 'blocks' => 1, 'values' => 3]);
});

test('a block with numbers must reference a docs/benchmarks JSON file', function () {
    expect(docsCheckBenchmarkFixture('unreferenced.md')['errors'])
        ->toBe(['unreferenced.md:1: the benchmark-results block contains benchmark numbers but references no docs/benchmarks/<file>.json']);
});

test('a latency missing from the referenced JSON is reported', function () {
    expect(docsCheckBenchmarkFixture('unknown-value.md')['errors'])
        ->toBe(['unknown-value.md:4: "9.99 ms" does not appear (rounded to 2 decimals) in docs/benchmarks/results.json']);
});

test('latencies outside the generated block are reported', function () {
    $result = docsCheckBenchmarkFixture('stray.md');

    expect($result['errors'])->toBe([
        'stray.md:3: latency "3 ms" outside a generated benchmark-results block',
        'stray.md:3: latency "0.5ms" outside a generated benchmark-results block',
    ])->and($result['pending'])->toBeTrue();
});

test('the pending placeholder passes and is flagged', function () {
    expect(docsCheckBenchmarkFixture('pending.md'))
        ->toBe(['errors' => [], 'pending' => true, 'blocks' => 1, 'values' => 0]);
});

test('referenced JSON files must exist and carry the contract keys', function () {
    expect(docsCheckBenchmarkFixture('bad-json.md')['errors'])->toBe([
        'bad-json.md:1: docs/benchmarks/incomplete.json lacks the top-level keys generated_at, environment',
        'bad-json.md:1: docs/benchmarks/missing.json does not exist',
    ]);
});

test('invalid JSON and non-object JSON are reported', function () {
    $root = sys_get_temp_dir().'/docs-bench-'.getmypid();
    @mkdir($root.'/docs/benchmarks', 0777, true);
    file_put_contents($root.'/docs/benchmarks/broken.json', '{');
    file_put_contents($root.'/docs/benchmarks/scalar.json', '3');
    $markdown = "<!-- b:start -->\ndocs/benchmarks/broken.json docs/benchmarks/scalar.json 1.00 ms\n<!-- b:end -->";

    $errors = (new BenchmarkResultsChecker($root))->check($markdown, 'b')['errors'];

    expect($errors)->toHaveCount(3)
        ->and($errors[0])->toStartWith('markdown:1: docs/benchmarks/broken.json is not valid JSON')
        ->and($errors[1])->toBe('markdown:1: docs/benchmarks/scalar.json is not a JSON object')
        ->and($errors[2])->toBe('markdown:2: "1.00 ms" does not appear (rounded to 2 decimals) in docs/benchmarks/broken.json, docs/benchmarks/scalar.json');

    array_map('unlink', glob($root.'/docs/benchmarks/*.json') ?: []);
});
