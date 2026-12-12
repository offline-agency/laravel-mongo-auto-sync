<?php

namespace Tests\Docs\Support;

use JsonException;

/**
 * Benchmark numbers in the documentation must be traceable to committed results.
 *
 * Contract: results are committed as JSON under docs/benchmarks/ (top-level keys schema, generated_at, environment
 * and scales or profiles). Generated tables live between <!-- NAME:start --> and <!-- NAME:end --> (README:
 * benchmark-summary, BENCHMARK.md: benchmark-results).
 *
 * (a) a block that contains a number with a unit ms or ops/s must reference at least one existing
 *     docs/benchmarks/<file>.json;
 * (b) every X.XX ms value of a block must be, rounded to 2 decimals, a number of the referenced JSON files;
 * (c) outside the blocks (and outside fenced code blocks) no latency number (\d+(\.\d+)? ?ms) may appear;
 * (d) "Benchmark results pending" in a block is allowed: the result is marked pending.
 */
final class BenchmarkResultsChecker
{
    public const PENDING = 'Benchmark results pending';

    private const REQUIRED_KEYS = ['schema', 'generated_at', 'environment'];

    public function __construct(private readonly string $root) {}

    /**
     * @return array{errors: list<string>, pending: bool, blocks: int, values: int}
     */
    public function check(string $markdown, string $blockName, string $label = 'markdown'): array
    {
        $errors = [];
        $pending = false;
        $values = 0;
        $start = '<!-- '.$blockName.':start -->';
        $end = '<!-- '.$blockName.':end -->';

        preg_match_all('/'.preg_quote($start, '/').'(.*?)'.preg_quote($end, '/').'/s', $markdown, $blocks, PREG_OFFSET_CAPTURE);
        foreach ($blocks[1] as [$block, $offset]) {
            $line = Markdown::lineAt($markdown, $offset);
            if (str_contains($block, self::PENDING)) {
                $pending = true;
            }
            if (! preg_match('/\d(?:[\d,]*\d)?(?:\.\d+)?\s?(?:ms|ops\/s)\b/', $block)) {
                continue;
            }

            preg_match_all('#docs/benchmarks/[A-Za-z0-9._-]+\.json#', $block, $references);
            $references = array_values(array_unique($references[0]));
            if ($references === []) {
                $errors[] = sprintf('%s:%d: the %s block contains benchmark numbers but references no docs/benchmarks/<file>.json', $label, $line, $blockName);

                continue;
            }

            $numbers = [];
            foreach ($references as $reference) {
                $json = $this->loadResults($reference, $errors, $label, $line);
                if ($json !== null) {
                    $numbers += $this->roundedNumbers($json);
                }
            }

            preg_match_all('/(\d{1,3}(?:,\d{3})+|\d+)\.(\d{2})\s?ms\b/', $block, $latencies, PREG_OFFSET_CAPTURE);
            foreach ($latencies[0] as $index => [$text, $latencyOffset]) {
                $values++;
                $value = str_replace(',', '', $latencies[1][$index][0]).'.'.$latencies[2][$index][0];
                if (! isset($numbers[$value])) {
                    $errors[] = sprintf('%s:%d: "%s" does not appear (rounded to 2 decimals) in %s', $label, Markdown::lineAt($markdown, $offset + $latencyOffset), $text, implode(', ', $references));
                }
            }
        }

        $outside = (string) preg_replace_callback('/'.preg_quote($start, '/').'.*?'.preg_quote($end, '/').'/s', fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n")), $markdown);
        $outside = Markdown::prose($outside);
        preg_match_all('/(?<![\w.])\d+(?:\.\d+)?\s?ms\b/', $outside, $stray, PREG_OFFSET_CAPTURE);
        foreach ($stray[0] as [$text, $strayOffset]) {
            $errors[] = sprintf('%s:%d: latency "%s" outside a generated %s block', $label, Markdown::lineAt($outside, $strayOffset), $text, $blockName);
        }

        return ['errors' => $errors, 'pending' => $pending, 'blocks' => count($blocks[1]), 'values' => $values];
    }

    /**
     * @param  list<string>  $errors
     * @return array<mixed>|null
     */
    private function loadResults(string $reference, array &$errors, string $label, int $line): ?array
    {
        $path = $this->root.'/'.$reference;
        if (! is_file($path)) {
            $errors[] = sprintf('%s:%d: %s does not exist', $label, $line, $reference);

            return null;
        }
        try {
            $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $errors[] = sprintf('%s:%d: %s is not valid JSON: %s', $label, $line, $reference, $exception->getMessage());

            return null;
        }
        if (! is_array($json)) {
            $errors[] = sprintf('%s:%d: %s is not a JSON object', $label, $line, $reference);

            return null;
        }
        $missing = array_diff(self::REQUIRED_KEYS, array_keys($json));
        if (! array_key_exists('scales', $json) && ! array_key_exists('profiles', $json)) {
            $missing[] = 'scales|profiles';
        }
        if ($missing !== []) {
            $errors[] = sprintf('%s:%d: %s lacks the top-level keys %s', $label, $line, $reference, implode(', ', $missing));
        }

        return $json;
    }

    /**
     * Every number of a decoded JSON document, formatted with 2 decimals (keys of the returned array).
     *
     * @param  array<mixed>  $json
     * @return array<string, true>
     */
    private function roundedNumbers(array $json): array
    {
        $numbers = [];
        array_walk_recursive($json, function (mixed $value) use (&$numbers): void {
            if (is_int($value) || is_float($value)) {
                $numbers[number_format(round((float) $value, 2), 2, '.', '')] = true;
            }
        });

        return $numbers;
    }
}
