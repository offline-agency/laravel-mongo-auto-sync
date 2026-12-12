<?php

namespace Tests\Docs\Support;

/**
 * Executable examples of the 4.x guides.
 *
 * A fenced block preceded by <!-- example:<id>:<kind>[ <argument>] --> belongs to the example <id> of its page. The
 * blocks of one example run in the order they appear:
 *
 *  - model          a ```php file declaring a class in App\Models (renamed to a namespace of its own when run);
 *  - env            a ```dotenv block: the MONGO_AUTO_SYNC_* variables are applied to the package configuration;
 *  - run            ```php statements; the variables of a run block are visible to the next ones;
 *  - stored <coll>  the ```json document of collection <coll> whose "_id" is a placeholder (below), as stored;
 *  - value <$var>   the ```json value of the variable <$var> after the previous run block;
 *  - worker         a ```bash queue:work command: the queued jobs of its --queue run now.
 *
 * Placeholders: after each run block every variable holding a model, $catalogItem for example, names its key
 * CATALOG_ITEM_ID. Stored and expected values are compared with ObjectIds as strings, ids replaced by their
 * placeholders and the top-level created_at / updated_at left out.
 */
final class DocsExamples
{
    public const KINDS = ['model', 'env', 'run', 'stored', 'value', 'worker'];

    /**
     * @return array<string, list<array{kind: string, argument: string, lang: string, code: string, line: int}>> examples of a Markdown text, by id
     */
    public static function parse(string $markdown): array
    {
        $lines = preg_split('/\R/', $markdown) ?: [];
        $markers = [];
        foreach ($lines as $index => $line) {
            if (preg_match('/^<!-- example:([a-z0-9-]+):([a-z]+)(?: ([^ ]+))? -->$/', trim($line), $match)) {
                $markers[$index + 1] = ['id' => $match[1], 'kind' => $match[2], 'argument' => $match[3] ?? ''];
            }
        }

        $examples = [];
        foreach (Markdown::codeBlocks($markdown) as $block) {
            $marker = $markers[$block['line'] - 1] ?? null;
            if ($marker === null) {
                continue;
            }
            $examples[$marker['id']][] = [
                'kind' => $marker['kind'],
                'argument' => $marker['argument'],
                'lang' => $block['lang'],
                'code' => $block['code'],
                'line' => $block['line'],
            ];
            unset($markers[$block['line'] - 1]);
        }
        foreach ($markers as $line => $marker) {
            $examples[$marker['id']][] = ['kind' => 'orphan', 'argument' => '', 'lang' => '', 'code' => '', 'line' => $line];
        }

        return $examples;
    }

    /**
     * Every example of the 4.x guides.
     *
     * @return array<string, array{0: string, 1: string}> "file#id" => [file, id]
     */
    public static function all(): array
    {
        $all = [];
        foreach (Markdown::userFiles(false) as $file) {
            foreach (array_keys(self::parse(Markdown::read($file))) as $id) {
                $all[$file.'#'.$id] = [$file, (string) $id];
            }
        }

        return $all;
    }

    /**
     * @return list<array{kind: string, argument: string, lang: string, code: string, line: int}>
     */
    public static function blocks(string $file, string $id): array
    {
        return self::parse(Markdown::read($file))[$id] ?? [];
    }

    public static function namespaceFor(string $id): string
    {
        return 'Tests\\Models\\DocsExamples\\'.str_replace(' ', '', ucwords(str_replace('-', ' ', $id)));
    }
}
