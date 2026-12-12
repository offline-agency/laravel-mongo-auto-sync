<?php

use Tests\Docs\Support\BenchmarkResultsChecker;
use Tests\Docs\Support\Markdown;

/*
 * No invented benchmark results: the numbers of README.md (benchmark-summary block) and BENCHMARK.md
 * (benchmark-results block) come from JSON results committed under docs/benchmarks/. See BenchmarkResultsChecker.
 */

test('benchmark numbers in the documentation are traceable to committed results', function (string $file, string $block) {
    if (! is_file(Markdown::root().'/'.$file)) {
        $this->markTestSkipped($file.' does not exist');
    }
    $result = (new BenchmarkResultsChecker(Markdown::root()))->check(Markdown::read($file), $block, $file);

    expect($result['errors'])->toBe([]);

    if ($result['pending']) {
        $this->markTestSkipped($file.': "'.BenchmarkResultsChecker::PENDING.'" placeholder, no results to verify yet');
    }
})->with([
    'README.md' => ['README.md', 'benchmark-summary'],
    'BENCHMARK.md' => ['BENCHMARK.md', 'benchmark-results'],
]);

test('committed benchmark result files carry the contract keys', function () {
    $files = glob(Markdown::root().'/docs/benchmarks/*.json') ?: [];
    if ($files === []) {
        $this->markTestSkipped('no docs/benchmarks/*.json committed yet');
    }
    foreach ($files as $path) {
        $json = json_decode((string) file_get_contents($path), true);
        expect($json)->toBeArray()
            ->toHaveKeys(['schema', 'generated_at', 'environment'])
            ->and(isset($json['scales']) || isset($json['profiles']))->toBeTrue(basename($path).' has neither scales nor profiles');
    }
});
