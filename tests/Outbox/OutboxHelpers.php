<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\SubItem;

/*
 * Helpers of the durable background sync (outbox) tests. Loaded once by tests/Outbox/*Test.php.
 */

const OBX_TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

function obxIsReplicaSet(): bool
{
    $hello = (array) DB::connection('mongodb')->getMongoDB()->command(['hello' => 1])->toArray()[0];

    return isset($hello['setName']);
}

/**
 * Background sync through the outbox: strict on a replica set, best effort on a standalone server (the worker
 * tests run on both; the atomicity tests are replica-set only).
 */
function obxEnable(?string $mode = null): void
{
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    config()->set('laravel-mongo-auto-sync.durable_sync', $mode ?? (obxIsReplicaSet() ? 'outbox' : 'outbox_best_effort'));
}

function obxReset(string $connection = 'mongodb'): void
{
    foreach (['navigation', 'sub_items', 'mongo_sync_outbox', 'wrt_sources', 'wrt_targets'] as $collection) {
        DB::connection($connection)->getCollection($collection)->deleteMany([]);
    }
}

/**
 * A navigation stored raw (no intent), its id.
 */
function obxNavigation(string $connection = 'mongodb', ?string $id = null): string
{
    $id ??= (string) new ObjectId;
    DB::connection($connection)->getCollection('navigation')->insertOne([
        '_id' => new ObjectId($id), 'text' => 'nav', 'code' => 'N', 'href' => 'h', 'title' => ['en' => 'nav'], 'sub_items' => [],
    ]);

    return $id;
}

function obxMini(string $navigationId): string
{
    return json_encode([['ref_id' => $navigationId, 'text' => 'nav', 'code' => 'N', 'title' => 'nav']]);
}

function obxStoreSubItem(string $navigationId, string $text, string $connection = 'mongodb'): SubItem
{
    return (new SubItem)->setConnection($connection)->storeWithSync(new Request, ['text' => $text, 'code' => 'S', 'href' => 'h', 'navigation' => obxMini($navigationId)]);
}

/**
 * The texts of the sub item copies stored on a navigation (raw document).
 *
 * @return list<string>
 */
function obxCopies(string $navigationId, string $connection = 'mongodb'): array
{
    $navigation = DB::connection($connection)->getCollection('navigation')->findOne(['_id' => new ObjectId($navigationId)], OBX_TYPEMAP);

    return array_map(fn (array $mini) => $mini['text']['en'] ?? '', $navigation['sub_items'] ?? []);
}

/**
 * The raw outbox intents, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function obxIntents(string $connection = 'mongodb'): array
{
    return DB::connection($connection)->getCollection('mongo_sync_outbox')->find([], OBX_TYPEMAP + ['sort' => ['created_at' => 1, 'change_id' => 1]])->toArray();
}

/**
 * @param  array<string, mixed>  $options
 * @return array{int, string}
 */
function obxCommand(array $options = []): array
{
    $exitCode = Artisan::call('mongo-sync:outbox', $options);

    return [$exitCode, Artisan::output()];
}
