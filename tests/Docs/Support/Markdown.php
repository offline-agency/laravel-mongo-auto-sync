<?php

namespace Tests\Docs\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads the Markdown documentation of the repository: which files are documentation, their fenced code blocks
 * and their prose. Line numbers are 1-based and refer to the original file, so a failure can name file:line.
 */
final class Markdown
{
    /** Comment placed on the line before a ```php block that is intentionally partial. */
    public const SKIP_PHP_MARKER = '<!-- docs-check:skip-php -->';

    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Every Markdown (and llms*.txt) file of the documentation, relative to the repository root.
     *
     * @return list<string>
     */
    public static function allFiles(?string $root = null): array
    {
        $root ??= self::root();
        $files = [];
        foreach (['README.md', 'CHANGELOG.md', 'BENCHMARK.md', 'CONTRIBUTING.md'] as $file) {
            if (is_file($root.'/'.$file)) {
                $files[] = $file;
            }
        }
        foreach ([...(glob($root.'/UPGRADE-*.md') ?: []), ...(glob($root.'/llms*.txt') ?: [])] as $path) {
            $files[] = basename($path);
        }
        if (is_dir($root.'/docs')) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/docs', FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
                    $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                }
            }
        }
        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * The user documentation of the current major version: README.md, BENCHMARK.md and docs/4.x/**.
     *
     * @return list<string>
     */
    public static function userFiles(bool $withBenchmark = true): array
    {
        return array_values(array_filter(self::allFiles(), fn (string $file): bool => $file === 'README.md'
            || ($withBenchmark && $file === 'BENCHMARK.md')
            || str_starts_with($file, 'docs/4.x/')));
    }

    public static function read(string $file, ?string $root = null): string
    {
        return (string) file_get_contents(($root ?? self::root()).'/'.$file);
    }

    /**
     * Fenced code blocks (``` or ~~~, indented or not).
     *
     * @return list<array{lang: string, code: string, line: int, skipPhp: bool}> line = line of the opening fence
     */
    public static function codeBlocks(string $markdown): array
    {
        $lines = preg_split('/\R/', $markdown) ?: [];
        $blocks = [];
        $open = null;
        foreach ($lines as $index => $line) {
            if ($open === null) {
                if (preg_match('/^\s{0,3}(`{3,}|~{3,})\s*([^`\s]*)/', $line, $match)) {
                    $previous = $index > 0 ? trim($lines[$index - 1]) : '';
                    $open = ['fence' => $match[1], 'lang' => strtolower($match[2]), 'line' => $index + 1, 'body' => [], 'skipPhp' => $previous === self::SKIP_PHP_MARKER];
                }

                continue;
            }
            if (preg_match('/^\s*'.preg_quote($open['fence'][0], '/').'{'.strlen($open['fence']).',}\s*$/', $line)) {
                $blocks[] = ['lang' => $open['lang'], 'code' => implode("\n", $open['body']), 'line' => $open['line'], 'skipPhp' => $open['skipPhp']];
                $open = null;

                continue;
            }
            $open['body'][] = $line;
        }

        return $blocks;
    }

    /**
     * The Markdown with every fenced code block (fences included) replaced by empty lines: line numbers are kept.
     */
    public static function prose(string $markdown): string
    {
        $lines = preg_split('/\R/', $markdown) ?: [];
        $fence = null;
        foreach ($lines as $index => $line) {
            if ($fence === null) {
                if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $match)) {
                    $fence = $match[1];
                    $lines[$index] = '';
                }

                continue;
            }
            if (preg_match('/^\s*'.preg_quote($fence[0], '/').'{'.strlen($fence).',}\s*$/', $line)) {
                $fence = null;
            }
            $lines[$index] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * 1-based line number of a byte offset.
     */
    public static function lineAt(string $text, int $offset): int
    {
        return substr_count(substr($text, 0, $offset), "\n") + 1;
    }

    /**
     * Inline code spans of a text (`code`), with their line.
     *
     * @return list<array{code: string, line: int}>
     */
    public static function inlineCode(string $text): array
    {
        preg_match_all('/(?<!`)`([^`\n]+)`(?!`)/', $text, $matches, PREG_OFFSET_CAPTURE);
        $spans = [];
        foreach ($matches[1] as [$code, $offset]) {
            $spans[] = ['code' => $code, 'line' => self::lineAt($text, $offset)];
        }

        return $spans;
    }

    /**
     * "Commands" written in the documentation: every line of a shell-like fenced block and every inline code span,
     * each with file:line, so a check can look for `php artisan ...` or `composer ...`.
     *
     * @param  list<string>  $files
     * @return list<array{text: string, where: string}>
     */
    public static function commandLines(array $files): array
    {
        $commands = [];
        foreach ($files as $file) {
            $markdown = self::read($file);
            foreach (self::codeBlocks($markdown) as $block) {
                if (! in_array($block['lang'], ['', 'bash', 'sh', 'shell', 'console', 'terminal', 'zsh', 'text'], true)) {
                    continue;
                }
                foreach (preg_split('/\R/', $block['code']) ?: [] as $offset => $line) {
                    $commands[] = ['text' => (string) preg_replace('/^\s*\$\s+/', '', $line), 'where' => $file.':'.($block['line'] + 1 + $offset)];
                }
            }
            foreach (self::inlineCode(self::prose($markdown)) as $span) {
                $commands[] = ['text' => $span['code'], 'where' => $file.':'.$span['line']];
            }
        }

        return $commands;
    }
}
