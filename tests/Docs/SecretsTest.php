<?php

use Tests\Docs\Support\Markdown;
use Tests\Docs\Support\SecretScanner;

/*
 * No credential is committed: every tracked text file is scanned. Keep the allow-list small and explicit: each
 * entry names one file and the matched text it accepts.
 */

/** @return list<array{0: string, 1: string}> */
function docsSecretAllowList(): array
{
    return [];
}

/** Fake secrets for the scanner's own tests, assembled at run time so that this file contains none. */
function docsFakeSecret(string $prefix, int $length, string $alphabet = 'A1b2C3d4E5'): string
{
    return $prefix.substr(str_repeat($alphabet, $length), 0, $length);
}

test('no tracked file contains a credential', function () {
    $root = Markdown::root();
    $scanner = new SecretScanner(docsSecretAllowList());
    $findings = [];
    $scanned = 0;
    foreach (SecretScanner::trackedFiles($root) as $file) {
        $path = $root.'/'.$file;
        if (filesize($path) > 2_000_000) {
            continue;
        }
        $content = (string) file_get_contents($path);
        if (str_contains($content, "\0")) {
            continue;
        }
        $scanned++;
        array_push($findings, ...$scanner->scan($file, $content));
    }

    expect($scanned)->toBeGreaterThan(50)
        ->and($findings)->toBe([]);
});

test('the scanner finds keys, tokens, MongoDB passwords and hard-coded passwords', function (string $content, string $kind) {
    expect((new SecretScanner)->scan('src/Example.php', $content))->toBe(['src/Example.php:1: '.$kind]);
})->with([
    'private key' => fn () => ['-----BEGIN '.'RSA PRIVATE KEY-----', 'private key'],
    'AWS key id' => fn () => [docsFakeSecret('AKIA', 16, 'ABCDEFGH23'), 'AWS access key id'],
    'AWS secret' => fn () => ['aws_secret_access_key = '.docsFakeSecret('', 40), 'AWS secret access key'],
    'GitHub token' => fn () => [docsFakeSecret('ghp_', 36), 'GitHub token'],
    'GitHub fine-grained token' => fn () => [docsFakeSecret('github_pat_', 40), 'GitHub fine-grained token'],
    'Slack token' => fn () => [docsFakeSecret('xoxb-', 24), 'Slack token'],
    'MongoDB URI' => fn () => ['mongodb+srv://app:'.'S3cr3tValue@cluster0.example.net/db', 'MongoDB URI with a password'],
    'password assignment' => fn () => ["'password' => '".'S3cr3tValue'."'", 'hard-coded password'],
]);

test('the scanner accepts placeholders, test fixtures and allow-listed text', function () {
    $scanner = new SecretScanner([['docs/example.md', 'AKIA']]);

    expect($scanner->scan('README.md', 'mongodb://user:<password>@localhost:27017 and mongodb://u:${MONGO_PASSWORD}@db'))->toBe([])
        ->and($scanner->scan('README.md', "'password' => env('DB_PASSWORD', '') and password: \"changeme\""))->toBe([])
        ->and($scanner->scan('tests/Fixture.php', "'password' => '".'hunter2'."'"))->toBe([])
        ->and($scanner->scan('docs/example.md', docsFakeSecret('AKIA', 16, 'ABCDEFGH23')))->toBe([]);
});

test('without git the tracked files are listed from the file system', function () {
    $files = SecretScanner::trackedFiles(__DIR__.'/fixtures/benchmark');

    expect($files)->toContain('README.md')
        ->and($files)->toContain('docs/benchmarks/results.json');
});
