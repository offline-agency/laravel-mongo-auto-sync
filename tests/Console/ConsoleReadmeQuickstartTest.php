<?php

/*
 * Runs the "Quickstart: embedded sync in 4.0" section of README.md as written: the model classes, the controller
 * calls and the request payloads are read from the README blocks marked with "<!-- quickstart:... -->", and the
 * stored documents are compared with the JSON shown there. A change to the quickstart that no longer matches the
 * package behaviour fails here.
 *
 * The only rewrite is the namespace: App\Models becomes Tests\Models\ConQuickstart, so the classes cannot clash
 * with the fixtures of other tests.
 */

use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;

const CON_QUICKSTART_NAMESPACE = 'Tests\\Models\\ConQuickstart';

/**
 * The fenced code blocks of the README marked with <!-- quickstart:$marker -->, in order.
 *
 * @return list<string>
 */
function conQuickstartBlocks(string $marker): array
{
    $readme = (string) file_get_contents(__DIR__.'/../../README.md');
    preg_match_all('/<!-- quickstart:'.preg_quote($marker, '/').' -->\s*```[a-z]*\n(.*?)\n```/s', $readme, $matches);

    return $matches[1];
}

function conQuickstartBlock(string $marker): string
{
    $blocks = conQuickstartBlocks($marker);
    expect($blocks)->toHaveCount(1, "README.md must contain exactly one quickstart:$marker block");

    return $blocks[0];
}

function conQuickstartNamespaced(string $code): string
{
    return str_replace('App\\Models', CON_QUICKSTART_NAMESPACE, $code);
}

function conQuickstartDeclareModels(): void
{
    if (class_exists(CON_QUICKSTART_NAMESPACE.'\\Post', false)) {
        return;
    }

    $models = conQuickstartBlocks('model');
    expect($models)->toHaveCount(4);
    foreach ($models as $model) {
        eval(substr(conQuickstartNamespaced($model), strlen('<?php')));
    }
}

/**
 * Runs the statement of the controller block that follows the "// $route" comment, with its use statements.
 */
function conQuickstartCall(string $route, Request $request, ?string $id = null): mixed
{
    $code = conQuickstartNamespaced(conQuickstartBlock('code'));
    preg_match_all('/^use [^;]+;$/m', $code, $uses);
    expect(preg_match('/^\/\/ '.preg_quote($route, '/').'\n(\$(\w+) = [^\n]+;)$/m', $code, $statement))->toBe(1, "no README call for $route");

    $run = static function (Request $request, ?string $id, string $php): mixed {
        return eval($php);
    };

    return $run($request, $id, implode("\n", $uses[0])."\n".$statement[1]."\nreturn \$".$statement[2].';');
}

/**
 * @param  array<string, string>  $ids
 */
function conQuickstartReplaceIds(string $json, array $ids): string
{
    return strtr($json, $ids);
}

/**
 * @param  array<string, string>  $ids
 */
function conQuickstartRequest(string $marker, string $method, array $ids): Request
{
    $payload = json_decode(conQuickstartReplaceIds(conQuickstartBlock($marker), $ids), true, 512, JSON_THROW_ON_ERROR);

    return Request::create('/quickstart', $method, $payload);
}

/**
 * The stored document as the README shows it: ObjectIds as strings, without the timestamps and the sync bookkeeping
 * fields (revision, incarnation, copy stamps).
 *
 * @return array<string, mixed>
 */
function conQuickstartStored(string $collection, string $id): array
{
    $document = DB::connection('mongodb')->getCollection($collection)->findOne(
        ['_id' => new ObjectId($id)],
        ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
    );
    expect($document)->toBeArray();
    unset($document['created_at'], $document['updated_at'], $document['_sync_revision'], $document['_sync_epoch'], $document['_sync_refs']);

    $normalise = function (mixed $value) use (&$normalise): mixed {
        return match (true) {
            $value instanceof ObjectId => (string) $value,
            is_array($value) => array_map($normalise, $value),
            default => $value,
        };
    };

    return $normalise($document);
}

/**
 * @param  array<string, string>  $ids
 * @return array<string, mixed>
 */
function conQuickstartExpected(string $marker, array $ids): array
{
    return json_decode(conQuickstartReplaceIds(conQuickstartBlock($marker), $ids), true, 512, JSON_THROW_ON_ERROR);
}

function conQuickstartCleanCollections(): void
{
    foreach (['posts', 'tags'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->deleteMany([]);
    }
}

beforeEach(function () {
    conQuickstartDeclareModels();
    conQuickstartCleanCollections();
});

afterEach(function () {
    conQuickstartCleanCollections();
});

dataset('con quickstart sync modes', [
    'synchronous (default)' => [false],
    'background sync, sync queue driver' => [true],
]);

test('the README quickstart stores the documented documents on source and target', function (bool $background) {
    if ($background) {
        config()->set('laravel-mongo-auto-sync.use_background_sync', true);
        config()->set('laravel-mongo-auto-sync.queue_connection', 'sync');
    }
    $jobs = 0;
    Queue::after(function (JobProcessed $event) use (&$jobs) {
        $jobs++;
    });

    $tag = conQuickstartCall('POST /tags', conQuickstartRequest('request-tag', 'POST', []));
    expect($tag)->toBeInstanceOf(CON_QUICKSTART_NAMESPACE.'\\Tag');
    $ids = ['TAG_ID' => (string) $tag->getKey()];

    $post = conQuickstartCall('POST /posts', conQuickstartRequest('request-post', 'POST', $ids));
    expect($post)->toBeInstanceOf(CON_QUICKSTART_NAMESPACE.'\\Post');
    $ids['POST_ID'] = (string) $post->getKey();

    expect(conQuickstartStored('posts', $ids['POST_ID']))->toEqual(conQuickstartExpected('stored-post', $ids))
        ->and(conQuickstartStored('tags', $ids['TAG_ID']))->toEqual(conQuickstartExpected('stored-tag', $ids));

    $updated = conQuickstartCall('PUT /posts/{id}', conQuickstartRequest('request-update', 'PUT', $ids), $ids['POST_ID']);
    expect((string) $updated->getKey())->toBe($ids['POST_ID'])
        ->and(conQuickstartStored('tags', $ids['TAG_ID']))->toEqual(conQuickstartExpected('stored-tag-after-update', $ids));

    // the background mode really went through the queue: one job for the post's tags on create and on update
    expect($jobs)->toBe($background ? 2 : 0);
})->with('con quickstart sync modes');

test('the README quickstart statements on removing a tag and deleting a post hold', function (bool $background) {
    if ($background) {
        config()->set('laravel-mongo-auto-sync.use_background_sync', true);
        config()->set('laravel-mongo-auto-sync.queue_connection', 'sync');
    }
    $tag = conQuickstartCall('POST /tags', conQuickstartRequest('request-tag', 'POST', []));
    $ids = ['TAG_ID' => (string) $tag->getKey()];
    $post = conQuickstartCall('POST /posts', conQuickstartRequest('request-post', 'POST', $ids));
    $ids['POST_ID'] = (string) $post->getKey();

    // "Sending "tags": "[]" removes the post from the tag"
    $payload = conQuickstartRequest('request-update', 'PUT', $ids)->all();
    $payload['tags'] = '[]';
    conQuickstartCall('PUT /posts/{id}', Request::create('/quickstart', 'PUT', $payload), $ids['POST_ID']);
    expect(conQuickstartStored('tags', $ids['TAG_ID'])['posts'])->toBe([])
        ->and(conQuickstartStored('posts', $ids['POST_ID'])['tags'])->toBe([]);

    // "$post->destroyWithSync() deletes the post and removes its copy from the tag"
    conQuickstartCall('PUT /posts/{id}', conQuickstartRequest('request-update', 'PUT', $ids), $ids['POST_ID']);
    expect(conQuickstartStored('tags', $ids['TAG_ID'])['posts'])->toHaveCount(1);
    $postClass = CON_QUICKSTART_NAMESPACE.'\\Post';
    $postClass::query()->findOrFail($ids['POST_ID'])->destroyWithSync();

    expect(DB::connection('mongodb')->getCollection('posts')->countDocuments())->toBe(0)
        ->and(conQuickstartStored('tags', $ids['TAG_ID'])['posts'])->toBe([]);
})->with('con quickstart sync modes');
