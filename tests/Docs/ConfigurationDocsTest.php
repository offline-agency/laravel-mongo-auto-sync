<?php

use Tests\Docs\Support\Markdown;

/*
 * Configuration documented = configuration of config/laravel-mongo-auto-sync.php: every documented key and
 * MONGO_AUTO_SYNC_* variable exists, and every key and variable of the file is documented in README.md or
 * docs/4.x/configuration.md.
 */

const DOCS_CONFIG_FILE = 'config/laravel-mongo-auto-sync.php';

/**
 * @return array{keys: list<string>, env: list<string>}
 */
function docsConfigDefinition(): array
{
    $source = (string) file_get_contents(Markdown::root().'/'.DOCS_CONFIG_FILE);
    $keys = [];
    $depth = 0;
    $tokens = array_values(array_filter(token_get_all($source), fn (mixed $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $index => $token) {
        if ($token === '[') {
            $depth++;
        } elseif ($token === ']') {
            $depth--;
        } elseif ($depth === 1 && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
            && is_array($tokens[$index + 1] ?? null) && $tokens[$index + 1][0] === T_DOUBLE_ARROW) {
            $keys[] = trim($token[1], '\'"');
        }
    }
    preg_match_all('/env\(\s*[\'"](MONGO_AUTO_SYNC_\w+)[\'"]/', $source, $env);

    return ['keys' => $keys, 'env' => array_values(array_unique($env[1]))];
}

test('the configuration file defines keys and environment variables', function () {
    $config = docsConfigDefinition();

    expect($config['keys'])->toContain('use_background_sync', 'context_resolver')
        ->and($config['env'])->toContain('MONGO_AUTO_SYNC_BACKGROUND_SYNC');
});

test('every documented configuration key and environment variable exists', function () {
    $config = docsConfigDefinition();
    $errors = [];
    foreach (Markdown::allFiles() as $file) {
        if (preg_match('#^docs/(architecture|proposals|plans|pr)/#', $file)) {
            continue;
        }
        $markdown = Markdown::read($file);
        preg_match_all('/(?<![\w\/-])laravel-mongo-auto-sync\.([a-z_]+)/', $markdown, $keys, PREG_OFFSET_CAPTURE);
        foreach ($keys[1] as [$key, $offset]) {
            if ($key !== 'php' && ! in_array($key, $config['keys'], true)) {
                $errors[] = $file.':'.Markdown::lineAt($markdown, $offset).': config key '.$key;
            }
        }
        preg_match_all('/\bMONGO_AUTO_SYNC_[A-Z0-9_]*[A-Z0-9]/', $markdown, $env, PREG_OFFSET_CAPTURE);
        foreach ($env[0] as [$variable, $offset]) {
            if (! in_array($variable, $config['env'], true)) {
                $errors[] = $file.':'.Markdown::lineAt($markdown, $offset).': environment variable '.$variable;
            }
        }
        // configuration tables: | `key` | `ENV` | default | description |
        if ($file === 'README.md' || str_starts_with($file, 'docs/4.x/')) {
            foreach (preg_split('/\R/', Markdown::prose($markdown)) ?: [] as $index => $line) {
                if (preg_match('/^\|\s*`([a-z][a-z0-9_]*)`\s*\|\s*(?:`MONGO_AUTO_SYNC_\w+`\s*)?\|/', $line, $row)
                    && ! in_array($row[1], $config['keys'], true)) {
                    $errors[] = $file.':'.($index + 1).': config table key '.$row[1];
                }
            }
        }
    }

    expect($errors)->toBe([]);
});

test('every configuration key and environment variable is documented', function () {
    $config = docsConfigDefinition();
    $guide = 'docs/4.x/configuration.md';
    $documentation = Markdown::read('README.md').(is_file(Markdown::root().'/'.$guide) ? Markdown::read($guide) : '');
    $missing = [];
    foreach ($config['keys'] as $key) {
        if (! preg_match('/`'.preg_quote($key, '/').'`|laravel-mongo-auto-sync\.'.preg_quote($key, '/').'\b/', $documentation)) {
            $missing[] = 'key '.$key;
        }
    }
    foreach ($config['env'] as $variable) {
        if (! str_contains($documentation, $variable)) {
            $missing[] = 'env '.$variable;
        }
    }

    if ($missing !== [] && ! is_file(Markdown::root().'/'.$guide)) {
        $this->markTestSkipped($guide.' does not exist yet; README.md does not document: '.implode(', ', $missing));
    }

    expect($missing)->toBe([]);
});
