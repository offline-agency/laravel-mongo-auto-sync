<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MongoDB\BSON\ObjectId;
use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;
use Tests\Docs\Support\DocsExamples;
use Tests\Docs\Support\Markdown;

/*
 * Runs the examples of the 4.x guides marked with <!-- example:<id>:<kind> --> (see DocsExamples): the models, the
 * calls and the stored documents shown in the page are the ones the package produces. Change the page and the
 * behaviour together.
 *
 * The only rewrites: App\Models becomes a namespace of the example, and the queue connection of an env block is
 * the test's mongodb queue driver (the queue name is kept).
 */

const DOCS_EXAMPLE_PAGES = [
    'docs/4.x/inverse-embedded-relationship-sync.md',
    'docs/4.x/queued-denormalized-sync.md',
    'docs/4.x/denormalized-read-models.md',
    'docs/4.x/embedsone-embedsmany-propagation.md',
    'docs/4.x/faq.md',
    'docs/4.x/alternatives.md',
];

function docsExampleCode(string $id, string $code): string
{
    return str_replace('App\\Models', DocsExamples::namespaceFor($id), $code);
}

/**
 * The value as the documentation shows it: ObjectIds as strings, ids replaced by their placeholders.
 *
 * @param  array<string, string>  $placeholders  id => placeholder
 */
function docsExampleNormalise(mixed $value, array $placeholders): mixed
{
    return match (true) {
        $value instanceof ObjectId => $placeholders[(string) $value] ?? (string) $value,
        $value instanceof Model => docsExampleNormalise($value->getAttributes(), $placeholders),
        $value instanceof Collection => docsExampleNormalise($value->all(), $placeholders),
        is_array($value) => array_map(fn (mixed $item): mixed => docsExampleNormalise($item, $placeholders), $value),
        is_string($value) => $placeholders[$value] ?? $value,
        default => $value,
    };
}

/**
 * @param  array<string, mixed>  $variables
 * @return array<string, string> id => placeholder of every variable holding a model
 */
function docsExamplePlaceholders(array $variables): array
{
    $placeholders = [];
    foreach ($variables as $name => $value) {
        if ($value instanceof Model && $value->getKey() !== null) {
            $placeholders[(string) $value->getKey()] = Str::upper(Str::snake($name)).'_ID';
        }
    }

    return $placeholders;
}

/**
 * @param  list<class-string>  $models
 */
function docsExampleClean(array $models): void
{
    foreach ($models as $model) {
        DB::connection('mongodb')->getCollection((new $model)->getTable())->deleteMany([]);
    }
    DB::connection('mongodb')->getCollection('jobs')->deleteMany([]);
}

dataset('docs examples', fn () => DocsExamples::all());

test('the guides with executable examples have at least one', function (string $page) {
    $examples = DocsExamples::parse(Markdown::read($page));

    expect($examples)->not->toBeEmpty($page.' has no <!-- example:... --> block');
})->with(DOCS_EXAMPLE_PAGES);

test('the example runs as documented', function (string $file, string $id) {
    $blocks = DocsExamples::blocks($file, $id);
    $where = fn (array $block): string => $file.':'.$block['line'].' (example '.$id.', '.$block['kind'].')';

    // models first: they are declared once per process
    $namespace = DocsExamples::namespaceFor($id);
    $models = [];
    foreach ($blocks as $block) {
        expect(in_array($block['kind'], DocsExamples::KINDS, true))->toBeTrue($where($block).': unknown kind or marker without a code block');
        if ($block['kind'] !== 'model') {
            continue;
        }
        expect(preg_match('/^class (\w+)/m', $block['code'], $class))->toBe(1, $where($block).': no class');
        $models[] = $namespace.'\\'.$class[1];
        if (! class_exists($namespace.'\\'.$class[1], false)) {
            eval(substr(docsExampleCode($id, $block['code']), strlen('<?php')));
        }
    }
    $collections = array_values(array_filter($models, fn (string $model): bool => is_subclass_of($model, Model::class) && ! is_subclass_of($model, DefaultMini::class)));
    docsExampleClean($collections);

    $failures = [];
    Event::listen(JobFailed::class, function (JobFailed $event) use (&$failures) {
        $failures[] = $event->exception;
    });

    $variables = [];
    $uses = [];
    $placeholders = [];
    try {
        foreach ($blocks as $block) {
            switch ($block['kind']) {
                case 'env':
                    preg_match_all('/^(MONGO_AUTO_SYNC_\w+)=(.*)$/m', $block['code'], $env, PREG_SET_ORDER);
                    expect($env)->not->toBeEmpty($where($block));
                    foreach ($env as [, $name, $value]) {
                        match ($name) {
                            'MONGO_AUTO_SYNC_BACKGROUND_SYNC' => config()->set('laravel-mongo-auto-sync.use_background_sync', filter_var($value, FILTER_VALIDATE_BOOLEAN)),
                            'MONGO_AUTO_SYNC_QUEUE_CONNECTION' => config()->set('laravel-mongo-auto-sync.queue_connection', 'mongodb'),
                            'MONGO_AUTO_SYNC_QUEUE_NAME' => config()->set('laravel-mongo-auto-sync.queue_name', $value),
                            'MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS' => config()->set('laravel-mongo-auto-sync.missing_relationships', $value),
                            'MONGO_AUTO_SYNC_LOGGING' => config()->set('laravel-mongo-auto-sync.logging', filter_var($value, FILTER_VALIDATE_BOOLEAN)),
                        };
                    }
                    break;
                case 'run':
                    $code = docsExampleCode($id, $block['code']);
                    preg_match_all('/^use [^;]+;$/m', $code, $own);
                    $inherited = array_diff($uses, $own[0]);
                    $uses = array_values(array_unique([...$uses, ...$own[0]]));
                    $run = static function (array $__variables, string $__code): array {
                        extract($__variables);
                        eval($__code);
                        $__defined = get_defined_vars();
                        unset($__defined['__variables'], $__defined['__code']);

                        return $__defined;
                    };
                    $variables = $run($variables, implode("\n", $inherited)."\n".$code);
                    $placeholders = docsExamplePlaceholders($variables) + $placeholders;
                    break;
                case 'stored':
                    $expected = json_decode($block['code'], true, 512, JSON_THROW_ON_ERROR);
                    $id_ = array_search($expected['_id'] ?? null, $placeholders, true);
                    expect($id_)->not->toBeFalse($where($block).': unknown _id placeholder');
                    $document = DB::connection('mongodb')->getCollection($block['argument'])->findOne(
                        ['_id' => preg_match('/^[0-9a-f]{24}$/', (string) $id_) ? new ObjectId((string) $id_) : $id_],
                        ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
                    );
                    expect($document)->toBeArray($where($block).': document not found');
                    // as the README quickstart: without the timestamps and the sync bookkeeping fields
                    unset($document['created_at'], $document['updated_at'], $document['_sync_revision'], $document['_sync_epoch'], $document['_sync_refs']);
                    expect(docsExampleNormalise($document, $placeholders))->toEqual($expected, $where($block));
                    break;
                case 'value':
                    $name = ltrim($block['argument'], '$');
                    expect(array_key_exists($name, $variables))->toBeTrue($where($block).': no variable $'.$name);
                    expect(docsExampleNormalise($variables[$name], $placeholders))->toEqual(json_decode($block['code'], true, 512, JSON_THROW_ON_ERROR), $where($block));
                    break;
                case 'worker':
                    expect(preg_match('/queue:work\b.*?--queue=(\S+)/', $block['code'], $queue))->toBe(1, $where($block));
                    runQueueWorker(['--queue' => $queue[1]]);
                    expect($failures)->toBe([], $where($block).': a job failed');
                    expect(DB::connection('mongodb')->getCollection('jobs')->countDocuments(['queue' => $queue[1]]))->toBe(0, $where($block).': jobs left on the queue');
                    break;
            }
        }
    } finally {
        docsExampleClean($collections);
    }

    expect($failures)->toBe([]);
})->with('docs examples');
