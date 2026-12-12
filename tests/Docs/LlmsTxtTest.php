<?php

/*
 * llms.txt is a curated index of the documentation and llms-full.txt is generated from the files it lists
 * (bin/build-llms.php). Neither may become a second source of truth: every link of llms.txt must name an existing
 * file of the repository, llms-full.txt must be what the generator produces, and the code of the "Verified usage"
 * section must still be in the README quickstart, which tests/Console/ConsoleReadmeQuickstartTest.php executes.
 */

const LLMS_RAW_BASE_URL = 'https://raw.githubusercontent.com/offline-agency/laravel-mongo-auto-sync/master/';
const LLMS_BLOB_BASE_URL = 'https://github.com/offline-agency/laravel-mongo-auto-sync/blob/master/';

function llmsTestRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * Runs bin/build-llms.php with the current PHP binary.
 *
 * @param  list<string>  $arguments
 * @return array{0: int, 1: string} exit code and combined output
 */
function llmsRunGenerator(array $arguments): array
{
    $process = proc_open(
        [PHP_BINARY, llmsTestRoot().'/bin/build-llms.php', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    expect($process)->not->toBeFalse();
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/**
 * The Markdown of llms.txt without its fenced code blocks.
 */
function llmsTestIndexProse(): string
{
    return (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents(llmsTestRoot().'/llms.txt'));
}

/**
 * A throwaway repository with the given files.
 *
 * @param  array<string, string>  $files  path => contents
 */
function llmsFixture(array $files): string
{
    $root = sys_get_temp_dir().'/llms-'.bin2hex(random_bytes(6));
    foreach ($files as $path => $contents) {
        if (! is_dir(dirname($root.'/'.$path))) {
            mkdir(dirname($root.'/'.$path), 0777, true);
        }
        file_put_contents($root.'/'.$path, $contents);
    }

    return $root;
}

function llmsRemoveFixture(string $root): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
    }
    rmdir($root);
}

test('every link of llms.txt points to an existing file of the repository', function () {
    preg_match_all('/\]\(([^)\s]+)\)/', llmsTestIndexProse(), $links);
    expect($links[1])->not->toBeEmpty();

    $missing = [];
    foreach ($links[1] as $url) {
        expect($url)->toStartWith(LLMS_RAW_BASE_URL);
        $path = substr($url, strlen(LLMS_RAW_BASE_URL));
        if (! is_file(llmsTestRoot().'/'.$path)) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe([]);
});

test('llms.txt follows the llmstxt.org layout', function () {
    $index = (string) file_get_contents(llmsTestRoot().'/llms.txt');

    expect($index)->toMatch('/\A# \S[^\n]*\n\n> \S/')
        ->and(llmsTestIndexProse())->toMatch('/^## /m')
        ->and(llmsTestIndexProse())->not->toMatch('/^#{3,} /m');
});

test('the committed llms-full.txt is the one bin/build-llms.php generates', function () {
    [$exit, $output] = llmsRunGenerator(['--check']);

    expect($exit)->toBe(0, $output);
});

test('the code of the "Verified usage" section of llms.txt is still in the README quickstart', function () {
    $index = (string) file_get_contents(llmsTestRoot().'/llms.txt');
    expect(preg_match('/^## Verified usage\n(.*?)(?=^## )/ms', $index, $section))->toBe(1);
    preg_match_all('/^```[a-z]*\n(.*?)^```/ms', $section[1], $blocks);
    expect($blocks[1])->not->toBeEmpty();

    $readme = (string) file_get_contents(llmsTestRoot().'/README.md');
    $absent = [];
    foreach ($blocks[1] as $block) {
        foreach (explode("\n", $block) as $line) {
            $line = rtrim(trim($line), ';');
            if ($line !== '' && ! str_contains($readme, $line)) {
                $absent[] = $line;
            }
        }
    }

    expect($absent)->toBe([]);
});

test('the generator concatenates the listed files in order and rewrites their relative links', function () {
    $root = llmsFixture([
        'llms.txt' => "# Demo\n\n> Summary.\n\n## Docs\n\n- [B](".LLMS_RAW_BASE_URL."docs/b.md): second\n- [A](".LLMS_RAW_BASE_URL."README.md): first\n\n```md\n- [ignored](https://example.com/not-a-file.md)\n```\n",
        'README.md' => "# A\n\nSee [b](docs/b.md#part), [top](#a), [site](https://example.com) and [dir](docs).\n\n```md\n[kept](docs/b.md)\n```\n\n[ref]: docs/b.md\n",
        'docs/b.md' => "# B\n\nBack to [the README](../README.md) and [the tests](../tests/).\n",
        'tests/.keep' => '',
    ]);

    try {
        [$exit, $output] = llmsRunGenerator(['--root='.$root]);
        expect($exit)->toBe(0, $output);
        $full = (string) file_get_contents($root.'/llms-full.txt');

        expect($full)->toStartWith("# Demo (full documentation)\n\n> Summary.\n")
            ->and(strpos($full, 'File: `docs/b.md`'))->toBeLessThan((int) strpos($full, 'File: `README.md`'))
            ->and($full)->toContain('[the README]('.LLMS_BLOB_BASE_URL.'README.md)')
            ->and($full)->toContain('[the tests](https://github.com/offline-agency/laravel-mongo-auto-sync/tree/master/tests)')
            ->and($full)->toContain('[b]('.LLMS_BLOB_BASE_URL.'docs/b.md#part)')
            ->and($full)->toContain('[top]('.LLMS_BLOB_BASE_URL.'README.md#a)')
            ->and($full)->toContain('[site](https://example.com)')
            ->and($full)->toContain('[dir](https://github.com/offline-agency/laravel-mongo-auto-sync/tree/master/docs)')
            ->and($full)->toContain("```md\n[kept](docs/b.md)\n```")
            ->and($full)->toContain('[ref]: '.LLMS_BLOB_BASE_URL.'docs/b.md');

        expect(llmsRunGenerator(['--check', '--root='.$root])[0])->toBe(0);

        file_put_contents($root.'/docs/b.md', "# B changed\n");
        expect(llmsRunGenerator(['--check', '--root='.$root])[0])->toBe(1);
    } finally {
        llmsRemoveFixture($root);
    }
});

test('the generator fails on a listed file that does not exist or is not in the repository', function (string $url, string $message) {
    $root = llmsFixture([
        'llms.txt' => "# Demo\n\n> Summary.\n\n## Docs\n\n- [A]({$url}): missing\n",
    ]);

    try {
        foreach ([[], ['--check']] as $arguments) {
            [$exit, $output] = llmsRunGenerator([...$arguments, '--root='.$root]);
            expect($exit)->toBe(2)
                ->and($output)->toContain($message);
        }
        expect(file_exists($root.'/llms-full.txt'))->toBeFalse();
    } finally {
        llmsRemoveFixture($root);
    }
})->with([
    'missing file' => [LLMS_RAW_BASE_URL.'docs/missing.md', 'docs/missing.md does not exist'],
    'external URL' => ['https://example.com/docs.md', 'is not a file of the repository'],
    'blob URL' => [LLMS_BLOB_BASE_URL.'README.md', 'is not a file of the repository'],
    'relative segments' => [LLMS_RAW_BASE_URL.'docs/../README.md', 'without anchor, query or relative segments'],
]);
