<?php

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use Tests\Docs\Support\Markdown;

/*
 * PHP in the documentation must be real: every ```php block of README.md and docs/4.x is valid PHP, every
 * OfflineAgency\MongoAutoSync\... name exists, and the documented sync API methods exist on MDModel.
 * A block that is partial on purpose is opted out with <!-- docs-check:skip-php --> on the line before its fence.
 */

/** Public API of MDModel that the documentation describes. */
const DOCS_MDMODEL_API = [
    'storeWithSync', 'updateWithSync', 'destroyWithSync', 'withoutTargetSync', 'withCoalescedTargetSync',
    'updateRelationWithSync', 'removeRelationWithSync', 'getRandom', 'getRandomRow', 'withWriteConstraint',
];

/**
 * @return array{invalid: list<string>, skipped: list<string>, checked: int}
 */
function docsPhpBlocks(): array
{
    $invalid = $skipped = [];
    $checked = 0;
    foreach (Markdown::userFiles(false) as $file) {
        foreach (Markdown::codeBlocks(Markdown::read($file)) as $block) {
            if ($block['lang'] !== 'php') {
                continue;
            }
            $where = $file.':'.$block['line'];
            if ($block['skipPhp']) {
                $skipped[] = $where;

                continue;
            }
            $checked++;
            $code = ltrim($block['code']);
            $source = str_starts_with($code, '<?php') ? $code : "<?php\n".$block['code'];
            try {
                token_get_all($source, TOKEN_PARSE);
            } catch (ParseError $error) {
                $line = $block['line'] + $error->getLine() - (str_starts_with($code, '<?php') ? 0 : 1);
                $invalid[] = $file.':'.$line.': '.$error->getMessage();
            }
        }
    }

    return ['invalid' => $invalid, 'skipped' => $skipped, 'checked' => $checked];
}

test('every php block of the README and of the 4.x documentation is valid PHP', function () {
    $blocks = docsPhpBlocks();

    expect($blocks['checked'])->toBeGreaterThan(0)
        ->and($blocks['invalid'])->toBe([]);
});

test('php blocks opted out of the syntax check', function () {
    $skipped = docsPhpBlocks()['skipped'];
    expect($skipped)->toBeArray();
    if ($skipped !== []) {
        $this->markTestSkipped(count($skipped).' php block(s) marked '.Markdown::SKIP_PHP_MARKER.': '.implode(', ', $skipped));
    }
});

test('the syntax check reports a broken block and honours the opt-out marker', function () {
    $markdown = "```php\n\$a = ;\n```\n\n".Markdown::SKIP_PHP_MARKER."\n```php\n\$model->storeWithSync(...);\n```\n";
    $blocks = Markdown::codeBlocks($markdown);

    expect($blocks)->toHaveCount(2)
        ->and($blocks[0]['skipPhp'])->toBeFalse()
        ->and($blocks[1]['skipPhp'])->toBeTrue()
        ->and(fn () => token_get_all("<?php\n".$blocks[0]['code'], TOKEN_PARSE))->toThrow(ParseError::class);
});

test('every OfflineAgency\MongoAutoSync name mentioned in the documentation exists', function () {
    $missing = [];
    foreach (Markdown::allFiles() as $file) {
        // designs and proposals describe classes that do not exist yet
        if (preg_match('#^docs/(architecture|proposals|plans|pr)/#', $file)) {
            continue;
        }
        $markdown = Markdown::read($file);
        preg_match_all('/OfflineAgency(?:\\\\{1,2})MongoAutoSync(?:(?:\\\\{1,2})[A-Za-z_][A-Za-z0-9_]*)*/', $markdown, $names, PREG_OFFSET_CAPTURE);
        foreach ($names[0] as [$name, $offset]) {
            $name = (string) preg_replace('/\\\\+/', '\\', $name);
            $relative = substr($name, strlen('OfflineAgency\MongoAutoSync'));
            $exists = class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name)
                || function_exists($name) || is_dir(Markdown::root().'/src'.str_replace('\\', '/', $relative));
            if (! $exists) {
                $missing[] = $file.':'.Markdown::lineAt($markdown, $offset).': '.$name;
            }
        }
    }

    expect($missing)->toBe([]);
});

test('the documented sync API exists on MDModel', function () {
    $missing = array_values(array_filter(DOCS_MDMODEL_API, fn (string $method): bool => ! method_exists(MDModel::class, $method)));

    expect($missing)->toBe([]);
});

test('every sync method called in the documentation exists on MDModel', function () {
    $unknown = [];
    foreach (Markdown::userFiles() as $file) {
        $markdown = Markdown::read($file);
        preg_match_all('/\b([a-zA-Z_]\w*(?:WithSync|TargetSync)|getRandom\w*)\s*\(/', $markdown, $calls, PREG_OFFSET_CAPTURE);
        foreach ($calls[1] as [$method, $offset]) {
            if (! method_exists(MDModel::class, $method)) {
                $unknown[] = $file.':'.Markdown::lineAt($markdown, $offset).': '.$method.'()';
            }
        }
    }

    expect($unknown)->toBe([]);
});
