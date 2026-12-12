<?php

use Tests\Docs\Support\Markdown;

/*
 * Documented Composer commands: the package name of `composer require` is the one of composer.json and every
 * `composer NAME` is a script of composer.json or a built-in Composer command.
 */

const DOCS_COMPOSER_BUILTINS = [
    'about', 'archive', 'audit', 'browse', 'bump', 'check-platform-reqs', 'clear-cache', 'config', 'create-project',
    'depends', 'diagnose', 'dump-autoload', 'exec', 'fund', 'global', 'help', 'home', 'init', 'install', 'licenses',
    'list', 'outdated', 'prohibits', 'reinstall', 'remove', 'require', 'run', 'run-script', 'search', 'self-update',
    'show', 'status', 'suggests', 'update', 'validate', 'why', 'why-not',
];

/**
 * @return array<string, mixed>
 */
function docsComposerJson(): array
{
    return (array) json_decode((string) file_get_contents(Markdown::root().'/composer.json'), true);
}

/**
 * @return list<array{command: string, arguments: string, where: string}>
 */
function docsComposerMentions(): array
{
    $mentions = [];
    foreach (Markdown::commandLines(Markdown::allFiles()) as $line) {
        preg_match_all('/(?<![\w\/.-])composer ([a-z][\w:-]*)([^`|;&\n]*)/', $line['text'], $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $mentions[] = ['command' => $match[1], 'arguments' => $match[2], 'where' => $line['where']];
        }
    }

    return $mentions;
}

test('composer require names the package of composer.json', function () {
    $name = docsComposerJson()['name'];
    $requires = 0;
    $errors = [];
    foreach (docsComposerMentions() as $mention) {
        if ($mention['command'] !== 'require') {
            continue;
        }
        foreach (preg_split('/\s+/', trim($mention['arguments'])) ?: [] as $argument) {
            $package = strtolower(explode(':', trim($argument, '"\''))[0]);
            if (str_starts_with($package, 'offline-agency/') || str_contains($package, 'mongo-auto-sync')) {
                $requires++;
                if ($package !== $name) {
                    $errors[] = $mention['where'].': '.$package.' (composer.json: '.$name.')';
                }
            }
        }
    }

    expect($requires)->toBeGreaterThan(0)
        ->and($errors)->toBe([]);
});

test('every documented composer command is a script of composer.json or a built-in command', function () {
    $scripts = array_keys((array) (docsComposerJson()['scripts'] ?? []));
    $errors = [];
    foreach (docsComposerMentions() as $mention) {
        if (! in_array($mention['command'], [...DOCS_COMPOSER_BUILTINS, ...$scripts], true)) {
            $errors[] = $mention['where'].': composer '.$mention['command'];
        }
    }

    expect($errors)->toBe([]);
});

test('the docs:check script runs the documentation checks', function () {
    expect(docsComposerJson()['scripts']['docs:check'] ?? null)
        ->toBe('vendor/bin/pest tests/Docs tests/Console/ConsoleDocsLinksTest.php');
});
