<?php

/*
 * The README and the in-repo documentation link to each other with relative paths: every link must point to a
 * file of the repository and, when it names a heading (#anchor) of a Markdown file, to an existing heading.
 */

function conDocsRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * @return list<string> Markdown files checked, relative to the repository root
 */
function conDocsFiles(): array
{
    $files = ['README.md', 'CHANGELOG.md', 'UPGRADE-4.0.md', 'UPGRADE-4.1.md', 'BENCHMARK.md', 'CONTRIBUTING.md'];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(conDocsRoot().'/docs', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
            $files[] = substr($file->getPathname(), strlen(conDocsRoot()) + 1);
        }
    }
    sort($files);

    return $files;
}

/**
 * GitHub heading anchors of a Markdown file (fenced code blocks ignored).
 *
 * @return list<string>
 */
function conDocsAnchors(string $path): array
{
    $markdown = (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents($path));
    preg_match_all('/^#{1,6}\s+(.+?)\s*#*\s*$/m', $markdown, $headings);
    $anchors = [];
    $seen = [];
    foreach ($headings[1] as $heading) {
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $heading);
        $slug = (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', mb_strtolower(trim($text)));
        $slug = str_replace(' ', '-', $slug);
        $anchors[] = isset($seen[$slug]) ? $slug.'-'.$seen[$slug] : $slug;
        $seen[$slug] = ($seen[$slug] ?? 0) + 1;
    }

    return $anchors;
}

/**
 * @return list<array{0: string, 1: string}> [file, link] pairs of broken relative links
 */
function conDocsBrokenLinks(): array
{
    $broken = [];
    foreach (conDocsFiles() as $file) {
        $markdown = (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents(conDocsRoot().'/'.$file));
        preg_match_all('/\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $markdown, $links);
        foreach ($links[1] as $link) {
            if (preg_match('#^(https?:|mailto:)#', $link)) {
                continue;
            }
            [$path, $anchor] = array_pad(explode('#', $link, 2), 2, null);
            $target = $path === '' ? conDocsRoot().'/'.$file : dirname(conDocsRoot().'/'.$file).'/'.$path;
            if (! file_exists($target)) {
                $broken[] = [$file, $link];

                continue;
            }
            if ($anchor !== null && $anchor !== '' && str_ends_with($target, '.md') && ! in_array($anchor, conDocsAnchors($target), true)) {
                $broken[] = [$file, $link];
            }
        }
    }

    return $broken;
}

test('relative links of the README and of the documentation point to existing files and headings', function () {
    expect(conDocsBrokenLinks())->toBe([]);
});

test('the README points to the in-repo 4.x documentation and marks the external site as 3.x only', function () {
    $readme = (string) file_get_contents(conDocsRoot().'/README.md');

    expect($readme)->toContain('](docs/4.x/README.md)')
        ->and(file_exists(conDocsRoot().'/docs/4.x/README.md'))->toBeTrue();

    // the only mention of the external site says it is for 3.x
    preg_match_all('/^.*docs\.offlineagency\.com.*$/m', $readme, $mentions);
    expect($mentions[0])->not->toBeEmpty();
    foreach ($mentions[0] as $line) {
        expect($line)->toContain('3.x only');
    }
});

test('the documentation index links every documentation file except plans, PR bodies and verification notes', function () {
    $index = (string) file_get_contents(conDocsRoot().'/docs/4.x/README.md');

    foreach (conDocsFiles() as $file) {
        if (! str_starts_with($file, 'docs/') || preg_match('#^docs/(4\.x|plans|pr|verification)/#', $file)) {
            continue;
        }
        expect($index)->toContain('../'.substr($file, strlen('docs/')));
    }
});
