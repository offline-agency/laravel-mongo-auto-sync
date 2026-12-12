<?php

use Tests\Docs\Support\Markdown;

/*
 * The requirements written in the documentation are those of composer.json, and the PHP versions of the README
 * compatibility table are tested by the CI matrix.
 */

const DOCS_CONSTRAINED_PACKAGES = ['php', 'laravel/framework', 'mongodb/laravel-mongodb', 'ext-mongodb'];

const DOCS_CURRENT_MAJOR = '4';

/**
 * The committed composer.json: the CI matrix rewrites the working copy (composer require "laravel/framework:13.*"
 * --no-update) before the tests run, and the documentation states the published constraints, not the matrix cell.
 */
function docsCommittedComposerJson(): string
{
    $root = Markdown::root();
    $process = proc_open(['git', '-C', $root, 'show', 'HEAD:composer.json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($process)) {
        $committed = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) === 0 && $committed !== '') {
            return $committed;
        }
    }

    // not a git checkout (an exported archive): the file as it is
    return (string) file_get_contents($root.'/composer.json');
}

/**
 * @return array<string, list<string>> package => the alternatives of its composer.json constraint (^12.77, ^13.46)
 */
function docsRequiredConstraints(): array
{
    $composer = (array) json_decode(docsCommittedComposerJson(), true);
    $constraints = [];
    foreach (DOCS_CONSTRAINED_PACKAGES as $package) {
        $constraint = (string) ($composer['require'][$package] ?? '');
        $constraints[$package] = array_values(array_filter(array_map('trim', preg_split('/\|\|?/', $constraint) ?: [])));
    }

    return $constraints;
}

/**
 * @return list<string> PHP versions of the tests matrix of build-ci.yml
 */
function docsCiPhpVersions(): array
{
    $workflow = (string) file_get_contents(Markdown::root().'/.github/workflows/build-ci.yml');
    preg_match('/^\s+php:\s*\[([^\]]+)\]/m', $workflow, $match);

    return array_values(array_map(fn (string $version): string => trim($version, " '\""), explode(',', $match[1] ?? '')));
}

test('composer.json declares the documented constraints', function () {
    foreach (docsRequiredConstraints() as $package => $alternatives) {
        expect($alternatives)->not->toBeEmpty($package.' is not required by composer.json');
    }
});

/**
 * @return list<string> composer.json constraints not written in the file
 */
function docsMissingConstraints(string $file): array
{
    $text = Markdown::read($file);
    $missing = [];
    foreach (docsRequiredConstraints() as $package => $alternatives) {
        foreach ($alternatives as $alternative) {
            if (! str_contains($text, $alternative)) {
                $missing[] = $package.' '.$alternative;
            }
        }
    }

    return $missing;
}

test('the README states the constraints of composer.json', function () {
    expect(docsMissingConstraints('README.md'))->toBe([]);
});

test('the 4.x installation and compatibility guides state the constraints of composer.json', function (string $file) {
    if (! is_file(Markdown::root().'/'.$file)) {
        $this->markTestSkipped($file.' does not exist yet');
    }

    expect(docsMissingConstraints($file))->toBe([]);
})->with(['docs/4.x/installation.md', 'docs/4.x/compatibility.md']);

test('the PHP versions of the README compatibility table are tested by CI', function () {
    $ci = docsCiPhpVersions();
    $readme = Markdown::prose(Markdown::read('README.md'));
    $errors = [];
    $rows = 0;
    $phpColumn = $packageColumn = null;
    foreach (preg_split('/\R/', $readme) ?: [] as $index => $line) {
        if (! str_starts_with(trim($line), '|')) {
            $phpColumn = $packageColumn = null;

            continue;
        }
        $cells = array_map('trim', explode('|', trim(trim($line), '|')));
        if ($phpColumn === null) {
            $phpColumn = array_search('PHP', $cells, true);
            $packageColumn = array_search('Package', $cells, true);
            if ($phpColumn === false || $packageColumn === false) {
                $phpColumn = $packageColumn = false;
            }

            continue;
        }
        if ($phpColumn === false || $packageColumn === false || preg_match('/^:?-+:?$/', $cells[0] ?? '')) {
            continue;
        }
        if (! preg_match('/(?<![\d.])'.DOCS_CURRENT_MAJOR.'\.\d+/', $cells[$packageColumn] ?? '')) {
            continue;
        }
        $rows++;
        preg_match_all('/\d+\.\d+/', $cells[$phpColumn] ?? '', $versions);
        foreach ($versions[0] as $version) {
            if (! in_array($version, $ci, true)) {
                $errors[] = 'README.md:'.($index + 1).': PHP '.$version.' is not in the build-ci.yml matrix ('.implode(', ', $ci).')';
            }
        }
    }

    expect($ci)->not->toBeEmpty()
        ->and($rows)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});
