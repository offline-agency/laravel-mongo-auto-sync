<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Tests\Docs\Support\Markdown;

/*
 * Documented Artisan commands of the package exist with the documented options. Commands of the host application
 * or of a demo project (queue:work, blog:benchmark, ...) are not checked, except vendor:publish, whose --provider
 * and --tag must name an existing service provider and one of its publish tags.
 */

const DOCS_PACKAGE_COMMAND = '/^(mongo-sync:|drop:collection$|model-doc:)/';

/**
 * Every `php artisan NAME ...` of README.md, BENCHMARK.md and docs/4.x.
 *
 * @return list<array{name: string, arguments: string, where: string}>
 */
function docsArtisanMentions(): array
{
    $mentions = [];
    foreach (Markdown::commandLines(Markdown::userFiles()) as $command) {
        preg_match_all('/php artisan ([a-z][\w:-]*)([^`|;&\n]*)/i', $command['text'], $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $mentions[] = ['name' => $match[1], 'arguments' => $match[2], 'where' => $command['where']];
        }
    }

    return $mentions;
}

/**
 * @return array<string, string> option name => value ('' for a flag)
 */
function docsArtisanOptions(string $arguments): array
{
    preg_match_all('/(?<![\w-])--([a-z][\w-]*)(?:=(?:"([^"]*)"|\'([^\']*)\'|(\S+)))?/i', $arguments, $matches, PREG_SET_ORDER);
    $options = [];
    foreach ($matches as $match) {
        $options[$match[1]] = trim(($match[2] ?? '').($match[3] ?? '').($match[4] ?? ''), '[]');
    }

    return $options;
}

test('the documentation mentions the package commands', function () {
    $names = array_column(docsArtisanMentions(), 'name');

    expect(preg_grep(DOCS_PACKAGE_COMMAND, $names))->not->toBeEmpty();
});

test('every documented package command is registered with the documented options', function () {
    $commands = Artisan::all();
    $errors = [];
    foreach (docsArtisanMentions() as $mention) {
        if (! preg_match(DOCS_PACKAGE_COMMAND, $mention['name'])) {
            continue;
        }
        $command = $commands[$mention['name']] ?? null;
        if ($command === null) {
            $errors[] = $mention['where'].': php artisan '.$mention['name'].' is not a command of the package';

            continue;
        }
        $global = $command->getApplication()?->getDefinition();
        foreach (array_keys(docsArtisanOptions($mention['arguments'])) as $option) {
            if (! $command->getDefinition()->hasOption($option) && ! $global?->hasOption($option)) {
                $errors[] = $mention['where'].': '.$mention['name'].' has no --'.$option.' option';
            }
        }
    }

    expect($errors)->toBe([]);
});

test('every package command name written in the documentation is registered', function () {
    $errors = [];
    foreach (Markdown::userFiles() as $file) {
        $markdown = Markdown::read($file);
        preg_match_all('/(?<![\w:-])(mongo-sync:[a-z][\w-]*|model-doc:[a-z][\w-]*)/', $markdown, $names, PREG_OFFSET_CAPTURE);
        foreach ($names[1] as [$name, $offset]) {
            if (! array_key_exists($name, Artisan::all())) {
                $errors[] = $file.':'.Markdown::lineAt($markdown, $offset).': '.$name;
            }
        }
    }

    expect($errors)->toBe([]);
});

test('documented vendor:publish commands name an existing provider and publish tag', function () {
    $errors = [];
    foreach (docsArtisanMentions() as $mention) {
        if ($mention['name'] !== 'vendor:publish') {
            continue;
        }
        $options = docsArtisanOptions($mention['arguments']);
        $provider = str_replace('\\\\', '\\', $options['provider'] ?? '');
        if ($provider !== '' && ! (class_exists($provider) && is_subclass_of($provider, ServiceProvider::class))) {
            $errors[] = $mention['where'].': '.$provider.' is not a service provider';

            continue;
        }
        $tag = $options['tag'] ?? '';
        if ($tag !== '' && ServiceProvider::pathsToPublish($provider !== '' ? $provider : null, $tag) === []) {
            $errors[] = $mention['where'].': no publish tag "'.$tag.'"'.($provider !== '' ? ' in '.$provider : '');
        }
    }

    expect($errors)->toBe([]);
});

test('the option parser reads flags, quoted values and bracketed optional flags', function () {
    expect(docsArtisanOptions(' "App\Models\Post" 100 [--force] --tag="config" --queue=default --x=\'y\''))
        ->toBe(['force' => '', 'tag' => 'config', 'queue' => 'default', 'x' => 'y']);
});
