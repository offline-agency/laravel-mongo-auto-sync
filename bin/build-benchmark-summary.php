<?php

/*
 * Writes the benchmark tables of README.md (benchmark-summary block) and BENCHMARK.md (benchmark-results block)
 * from the result files committed under docs/benchmarks/. Every number in the tables is read from those files:
 * nothing is typed by hand (tests/Docs/BenchmarkResultsTest.php checks it).
 *
 *   php bin/build-benchmark-summary.php           rewrite the two blocks
 *   php bin/build-benchmark-summary.php --check   exit 1 when a block differs from what the files give
 *   --root=<dir>                                  repository root (default: the parent of bin/)
 *
 * The result files are the raw JSON reports of `php artisan blog:benchmark` in offline-agency/laravel-mongodb-blog,
 * copied unchanged (their SHA-256 is listed in docs/benchmarks/SHA256SUMS).
 */

const RUNS = [
    // file => what it is; the first existing one feeds the README summary
    'v4.6.0-smoke.json' => 'v4.6.0, 1,000 articles',
    'v4.6.0-smoke-journaled.json' => 'v4.6.0, 1,000 articles, MongoDB writes wait for the journal',
    'v4.6.0-medium.json' => 'v4.6.0, 10,000 articles',
    'v4.6.0-large.json' => 'v4.6.0, 100,000 articles',
    'v4.6.0-full.json' => 'v4.6.0, fan-out study at 1,000 articles',
    'v4.1.0-smoke.json' => 'earlier run: v4.1.0, 1,000 articles',
    'v4.1.0-smoke-journaled.json' => 'earlier run: v4.1.0, 1,000 articles, MongoDB writes wait for the journal',
    'v4.1.0-medium.json' => 'earlier run: v4.1.0, 10,000 articles',
    'v4.1.0-large.json' => 'earlier run: v4.1.0, 100,000 articles',
    'v4.1.0-full.json' => 'earlier run: v4.1.0, fan-out study at 1,000 articles (the scales of the 2026-11-29 run)',
];

const LABELS = [
    'read_article_detail' => 'Article detail (by slug)',
    'read_article_by_id' => 'Article by primary key',
    'read_category_page' => 'Category page, first 10',
    'read_filtered_page' => 'Date filter, page 3',
    'read_article_list' => 'Article list, first 10',
    'read_category_detail' => 'Category detail, all its articles',
    'create_article' => 'Create article',
    'import_articles' => 'Import a batch',
    'rename_article' => 'Rename article',
    'reassign_article' => 'Move to another category',
    'bulk_update_articles' => 'Bulk reschedule',
    'rename_category' => 'Rename category',
    'delete_article' => 'Delete article',
    'bulk_delete_articles' => 'Bulk delete',
];

const SUMMARY_OPERATIONS = ['read_article_detail', 'read_category_page', 'read_category_detail', 'create_article', 'rename_article', 'reassign_article', 'rename_category', 'delete_article'];

const NAMES = [
    'mysql' => 'MySQL',
    'mongodb_referenced' => 'MongoDB refs',
    'mongodb_autosync' => 'AutoSync sync',
    'mongodb_autosync_queue' => 'AutoSync queue',
    'mongodb_manual' => 'Manual copies',
];

const DEMO = 'https://github.com/offline-agency/laravel-mongodb-blog';

$options = getopt('', ['check', 'root:']);
$root = rtrim(is_string($options['root'] ?? null) ? $options['root'] : dirname(__DIR__), '/');
$check = array_key_exists('check', $options);

$runs = [];
foreach (RUNS as $file => $what) {
    $path = "$root/docs/benchmarks/$file";
    if (! is_file($path)) {
        continue;
    }
    $report = json_decode((string) file_get_contents($path), true);
    if (! is_array($report) || ($report['schema'] ?? null) !== 2 || ($report['status'] ?? null) !== 'passed') {
        fwrite(STDERR, "docs/benchmarks/$file is not a passed blog:benchmark report (schema 2)\n");
        exit(2);
    }
    $runs[$file] = ['what' => $what, 'report' => $report];
}

$blocks = [
    'README.md' => ['benchmark-summary', summary($runs)],
    'BENCHMARK.md' => ['benchmark-results', results($runs)],
];

$stale = [];
foreach ($blocks as $file => [$name, $content]) {
    $path = "$root/$file";
    $markdown = (string) file_get_contents($path);
    $pattern = '/(<!-- '.$name.':start -->\n).*?(<!-- '.$name.':end -->)/s';
    if (preg_match($pattern, $markdown) !== 1) {
        fwrite(STDERR, "$file has no $name block\n");
        exit(2);
    }
    $updated = (string) preg_replace_callback($pattern, fn (array $m) => $m[1].$content.$m[2], $markdown);
    if ($updated === $markdown) {
        continue;
    }
    if ($check) {
        $stale[] = $file;

        continue;
    }
    file_put_contents($path, $updated);
    echo "updated $file\n";
}
if ($stale !== []) {
    fwrite(STDERR, 'stale benchmark block in '.implode(', ', $stale).": run php bin/build-benchmark-summary.php\n");
    exit(1);
}
exit(0);

function ms(float|int $value): string
{
    return sprintf('%.2F', round((float) $value, 2));
}

/**
 * @param  array<string, array{what: string, report: array<string, mixed>}>  $runs
 */
function summary(array $runs): string
{
    if ($runs === []) {
        return "_Benchmark results pending: see [BENCHMARK.md](BENCHMARK.md)._\n";
    }
    $file = array_key_first($runs);
    $report = $runs[$file]['report'];
    $scale = $report['scales'][0];
    $lines = [
        sprintf('Measured with laravel-mongo-auto-sync %s on %s (%s), %s articles, %s categories, %d links per article, %d measured samples x %d repetitions per operation; one PHP client, wall-clock time of the call. Source: [docs/benchmarks/%s](docs/benchmarks/%s).',
            $report['environment']['packages']['offline-agency/laravel-mongo-auto-sync']['version'],
            substr((string) $report['generated_at'], 0, 10), hardware($report),
            number_format($scale['articles']), number_format($scale['categories']), $scale['links_per_article'],
            $scale['samples'], $scale['repetitions'], $file, $file),
        '',
        'p50 / p95 per call:',
        '',
        '| Operation | '.implode(' | ', array_map(fn ($a) => NAMES[$a], array_keys(NAMES))).' |',
        '|---|'.str_repeat('---:|', count(NAMES)),
    ];
    foreach (SUMMARY_OPERATIONS as $operation) {
        $cells = [];
        foreach (array_keys(NAMES) as $adapter) {
            $entry = $scale['operations'][$operation][$adapter];
            $cells[] = ms($entry['p50_ms']).' / '.ms($entry['p95_ms']).' ms';
        }
        $lines[] = '| '.LABELS[$operation].' | '.implode(' | ', $cells).' |';
    }
    $queue = $scale['operations']['rename_category']['mongodb_autosync_queue']['queued']['consistency'] ?? null;
    $lines[] = '';
    $lines[] = 'How to read it:';
    $lines[] = '';
    $lines[] = '- AutoSync queue is the time of the call only: the copies are written later by a worker. Until every copy is written (end-to-end consistency) a category rename took '.($queue === null ? 'n/a' : ms($queue['p50_ms']).' ms at p50').'; [BENCHMARK.md](BENCHMARK.md) has the consistency time of every write. Queueing moves the work, it does not remove it.';
    $commands = fn (string $operation) => implode(', ', array_map(fn ($a) => NAMES[$a].' '.$scale['operations'][$operation][$a]['db_commands']['per_call_p50'], array_keys(NAMES)));
    $lines[] = '- Database commands per call (p50): article detail '.$commands('read_article_detail').'; category rename '.$commands('rename_category').'. Embedded copies save the second query of a read and pay one more update per document that holds a copy when a copied field changes; whether that pays off depends on the operation and the size, as the table shows.';
    $lines[] = '- One machine per run, one client, no concurrency: the numbers compare designs, they do not predict your production latency. Every run checks that the five implementations return the same data and keep both directions of every link consistent.';
    $order = $scale['link_order']['order_only_differences'] ?? [];
    if (array_filter($order) !== []) {
        $lines[] = sprintf('- v4.1.0 does not keep the order of an EmbedsMany list when a copied source changes (the copy moves to the end; fixed in 4.2.0): the run counted %s order-only differences, checked with `--link-order=unordered`.', implode(', ', array_map(fn ($a, $n) => NAMES[$a]." $n", array_keys(array_filter($order)), array_filter($order))));
    }

    return implode("\n", $lines)."\n";
}

/**
 * @param  array<string, array{what: string, report: array<string, mixed>}>  $runs
 */
function results(array $runs): string
{
    if ($runs === []) {
        return "Benchmark results pending: run `php artisan blog:benchmark` in laravel-mongodb-blog and commit the JSON result under docs/benchmarks/.\n";
    }
    $lines = [];
    foreach ($runs as $file => ['what' => $what, 'report' => $report]) {
        $environment = $report['environment'];
        $package = $environment['packages']['offline-agency/laravel-mongo-auto-sync'];
        $lines[] = "### $what";
        $lines[] = '';
        $lines[] = sprintf('Source: [docs/benchmarks/%s](docs/benchmarks/%s), written by `%s` on %s. Package %s (%s), %s, PHP %s, %s; %s; durability %s.',
            $file, $file, $report['command'], $report['generated_at'], $package['version'], substr((string) $package['reference'], 0, 7),
            servers($report), $environment['php'], 'laravel/framework '.$environment['packages']['laravel/framework']['version'],
            hardware($report), $report['durability'] ?? 'default');
        $lines[] = '';
        foreach ($report['scales'] as $scale) {
            $lines[] = sprintf('**%s articles, %s categories, %d links per article** (%d warm-up + %d measured samples x %d repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.',
                number_format($scale['articles']), number_format($scale['categories']), $scale['links_per_article'], $scale['warmup'], $scale['samples'], $scale['repetitions']);
            $lines[] = '';
            $lines[] = '| Operation | '.implode(' | ', array_map(fn ($a) => NAMES[$a], array_keys(NAMES))).' |';
            $lines[] = '|---|'.str_repeat('---:|', count(NAMES));
            foreach (LABELS as $operation => $label) {
                $cells = [];
                foreach (array_keys(NAMES) as $adapter) {
                    $entry = $scale['operations'][$operation][$adapter];
                    $cell = ms($entry['p50_ms']).' / '.ms($entry['p95_ms']).' ms';
                    if (isset($entry['queued'])) {
                        $cell .= ' ('.ms($entry['queued']['consistency']['p50_ms']).' ms)';
                    }
                    $cells[] = $cell;
                }
                $lines[] = "| $label | ".implode(' | ', $cells).' |';
            }
            $order = array_filter($scale['link_order']['order_only_differences'] ?? []);
            if ($order !== []) {
                $lines[] = '';
                $lines[] = 'Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: '.implode(', ', array_map(fn ($a, $n) => NAMES[$a]." $n", array_keys($order), $order)).'.';
            }
            $lines[] = '';
        }
    }
    foreach (array_keys($runs) as $file) {
        $svg = preg_replace('/\.json$/', '.svg', $file);
        if (is_file($GLOBALS['root']."/docs/benchmarks/$svg")) {
            $lines[] = "![Latency per operation, p50 and p95, {$runs[$file]['what']}](docs/benchmarks/$svg)";
            $lines[] = '';
        }
    }
    $lines[] = 'Every run above passed its checks (identical results across the five implementations, consistent links in both directions, no full collection or table scan on the reads). Raw samples per repetition, p99, mean and standard deviation, memory, database commands per call, storage and query plans are in the JSON files and in the generated reports of the demo ('.DEMO.'/tree/main/docs/benchmarks).';

    return implode("\n", $lines)."\n";
}

/**
 * @param  array<string, mixed>  $report
 */
function hardware(array $report): string
{
    $environment = $report['environment'];

    $cpu = $environment['hardware']['cpu'] ?? null;
    $host = $environment['host'] ?? null;

    return (string) ($host === null ? $cpu : ($cpu === null ? $host : "$host, $cpu"));
}

/**
 * @param  array<string, mixed>  $report
 */
function servers(array $report): string
{
    $servers = [];
    foreach ($report['adapters'] as $adapter) {
        $servers[$adapter['server']] = true;
    }

    return implode(', ', array_keys($servers));
}
