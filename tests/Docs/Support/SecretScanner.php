<?php

namespace Tests\Docs\Support;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Looks for credentials committed by mistake: private keys, cloud and GitHub / Slack tokens, MongoDB URIs with a
 * real password and hard-coded password assignments (the latter outside tests/, whose fixtures use fake ones).
 */
final class SecretScanner
{
    /** @var array<string, string> name => pattern */
    private const PATTERNS = [
        'private key' => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY(?: BLOCK)?-----/',
        'AWS access key id' => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
        'AWS secret access key' => '/aws_secret_access_key\s*[=:]\s*["\']?[A-Za-z0-9\/+=]{40}/i',
        'GitHub token' => '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{36}\b/',
        'GitHub fine-grained token' => '/\bgithub_pat_[A-Za-z0-9_]{22,}/',
        'Slack token' => '/\bxox[abposr]-[A-Za-z0-9-]{10,}/',
        'Slack webhook' => '#hooks\.slack\.com/services/T[A-Z0-9]+/B[A-Z0-9]+/[A-Za-z0-9]+#',
    ];

    /** Placeholder passwords accepted in documentation and examples. */
    private const PLACEHOLDER = '/^(?:<[^>]*>|\{[^}]*\}|\$\{?\w+\}?|%s|\*+|x{3,}|\.{3}|password|pass|pwd|secret|changeme|example|your[-_]?password|<?redacted>?)$/i';

    /**
     * @param  list<array{0: string, 1: string}>  $allowList  [path, text] pairs: a finding of that file whose matched
     *                                                        text contains that text is ignored
     */
    public function __construct(private readonly array $allowList = []) {}

    /**
     * @return list<string> findings as "path:line: kind"
     */
    public function scan(string $path, string $content): array
    {
        $findings = [];
        foreach (self::PATTERNS as $kind => $pattern) {
            preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$text, $offset]) {
                $findings[] = [$kind, $text, $offset];
            }
        }

        preg_match_all('#mongodb(?:\+srv)?://([^:@/\s"\'`]+):([^@/\s"\'`]+)@#', $content, $uris, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($uris as $uri) {
            if (! preg_match(self::PLACEHOLDER, rawurldecode($uri[2][0]))) {
                $findings[] = ['MongoDB URI with a password', $uri[0][0], $uri[0][1]];
            }
        }

        if (! str_starts_with($path, 'tests/')) {
            preg_match_all('/["\']?\b(?:password|passwd|pwd)["\']?\s*(?:=>|=|:)\s*(["\'])([^"\'\n]+)\1/i', $content, $assignments, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
            foreach ($assignments as $assignment) {
                if (! preg_match(self::PLACEHOLDER, $assignment[2][0])) {
                    $findings[] = ['hard-coded password', $assignment[0][0], $assignment[0][1]];
                }
            }
        }

        $reported = [];
        foreach ($findings as [$kind, $text, $offset]) {
            foreach ($this->allowList as [$allowedPath, $allowedText]) {
                if ($allowedPath === $path && str_contains($text, $allowedText)) {
                    continue 2;
                }
            }
            $reported[] = sprintf('%s:%d: %s', $path, Markdown::lineAt($content, $offset), $kind);
        }

        return $reported;
    }

    /**
     * Tracked files (git ls-files) or, without git, every file outside vendor/ and the build directories.
     *
     * @return list<string> paths relative to $root
     */
    public static function trackedFiles(string $root): array
    {
        $output = [];
        $status = 1;
        if (is_dir($root.'/.git') || is_file($root.'/.git')) {
            exec('git -C '.escapeshellarg($root).' ls-files -z 2>/dev/null', $output, $status);
        }
        if ($status === 0 && $output !== []) {
            return array_values(array_filter(explode("\0", implode("\n", $output)), fn (string $file): bool => $file !== '' && is_file($root.'/'.$file)));
        }

        $skip = ['.git', 'vendor', 'node_modules', 'build', '.phpunit.cache', '.idea'];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), $skip, true)),
        ));
        $files = [];
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($files);

        return $files;
    }
}
