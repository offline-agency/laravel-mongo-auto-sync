# Laravel MongoDB Auto Sync

Keep the denormalized, embedded copies of your MongoDB documents in sync in Laravel. Declare an `EmbedsOne` / `EmbedsMany` relationship and its inverse once; `storeWithSync()`, `updateWithSync()` and `destroyWithSync()` then write the document and update (or remove) its copy on every related document, either in the same request or on a Laravel queue. Built on [mongodb/laravel-mongodb](https://github.com/mongodb/laravel-mongodb).

[![CI](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/workflows/build-ci.yml/badge.svg?branch=master)](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/workflows/build-ci.yml)
[![Coverage](https://img.shields.io/codecov/c/github/offline-agency/laravel-mongo-auto-sync/master)](https://app.codecov.io/gh/offline-agency/laravel-mongo-auto-sync)
[![PHPStan level max](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon)
[![Latest Stable Version](https://img.shields.io/packagist/v/offline-agency/laravel-mongo-auto-sync)](https://packagist.org/packages/offline-agency/laravel-mongo-auto-sync)
[![Total Downloads](https://img.shields.io/packagist/dt/offline-agency/laravel-mongo-auto-sync)](https://packagist.org/packages/offline-agency/laravel-mongo-auto-sync/stats)
[![GitHub release](https://img.shields.io/github/v/release/offline-agency/laravel-mongo-auto-sync)](https://github.com/offline-agency/laravel-mongo-auto-sync/releases)
[![PHP version](https://img.shields.io/packagist/dependency-v/offline-agency/laravel-mongo-auto-sync/php)](composer.json)
[![Laravel version](https://img.shields.io/packagist/dependency-v/offline-agency/laravel-mongo-auto-sync/laravel/framework?label=laravel)](composer.json)
[![License](https://img.shields.io/github/license/offline-agency/laravel-mongo-auto-sync)](LICENSE.md)
[![Documentation](https://img.shields.io/badge/docs-4.x-blue)](docs/4.x/README.md)

This README documents **4.x**. Start with the [quickstart](#quickstart-embedded-sync-in-40), then the [4.x documentation](docs/4.x/README.md).

## Why use it

In MongoDB the fastest read is one document that already contains what the page shows: a post with its tags, a tag with its posts, an order with its customer. The price is that every copy must be updated when the original changes. Done by hand, that means a `$push`, `$pull` or `$set` on every related collection, for every relationship, in every controller that writes, plus the cases that are easy to forget (a tag removed from a post, a deleted post, a retried request).

This package moves that work into the model definition:

- you describe each relationship and its inverse once, in `$mongoRelation`;
- the sync methods write the source document and keep every embedded copy up to date;
- reads stay plain laravel-mongodb queries on one collection, with no `$lookup` and no extra query per relationship.

The trade-off is deliberate: **writes do more work** (one source write plus the target updates, now or on a queue) so that **reads touch a single document**. It fits read-heavy applications such as blogs, catalogues, e-commerce front ends and APIs for mobile apps or static sites. It is not a way to make writes faster. See the [demo blog](https://github.com/offline-agency/laravel-mongodb-blog) and the [benchmarks](#benchmarks).

## Key features

- Automatic sync of inverse embedded relationships (`EmbedsOne`, `EmbedsMany`) after every `storeWithSync()`, `updateWithSync()` and `destroyWithSync()`.
- "Mini" models (`DefaultMini`) that choose which fields are copied to the other side.
- Synchronous sync by default, or background sync with a queued `SyncTargetJob` (eventual consistency, at most one job per relationship and operation, idempotent atomic target updates).
- Referenced relationships (`HasOne` / `HasMany`) with ownership checks and optional MongoDB transactions.
- Per-operation switches: partial requests (`request_type`), `sync_targets`, `transaction`, `withoutTargetSync()`, `withCoalescedTargetSync()`.
- Connections and tenant databases through a `SyncContext` resolver.
- Console commands to check model configuration, find and repair broken copies, and resync a collection.
- PHPStan at level max and 100% line coverage enforced in CI, on PHP 8.4 to 8.6, Laravel 12 and 13, MongoDB 7.0 and 8.0.

## Compatibility

| Package | PHP | Laravel | `mongodb/laravel-mongodb` | `ext-mongodb` |
| --- | --- | --- | --- | --- |
| 4.1 | ^8.4 (tested: 8.4, 8.5, 8.6) | ^12.77 \| ^13.46 | ^5.12.2 | ^2.5.10 |
| 4.0 | 8.4, 8.5, 8.6 | 12.69+ / 13.30+ | 5.12.2+ | 2.4+ |
| 2.x / 3.x (legacy) | 7.4+ | 5.x - 8.x | `jenssegers/mongodb` | |

CI ([build-ci.yml](.github/workflows/build-ci.yml)) runs the test suite on every combination of PHP 8.4, 8.5, 8.6, Laravel 12 and 13 and MongoDB 7.0 and 8.0 (standalone), except PHP 8.6 with Laravel 13 (Pest does not support it yet), plus the lowest allowed dependency versions, the exact `mongodb/laravel-mongodb` 5.12.2 reference and a MongoDB 8.0 replica set for transactions. Every dependency floor is the first release without a published security advisory (checked on 2026-12-11). Verified combinations and runs: [docs/compatibility/test-matrix.md](docs/compatibility/test-matrix.md); details: [docs/4.x/compatibility.md](docs/4.x/compatibility.md).

## Installation

```bash
composer require offline-agency/laravel-mongo-auto-sync
```

The service provider is registered by package discovery. Configure the `mongodb` connection as described by [mongodb/laravel-mongodb](https://www.mongodb.com/docs/drivers/php/laravel-mongodb/current/). More: [docs/4.x/installation.md](docs/4.x/installation.md).

### Configuration

Publishing the configuration is optional:

```bash
php artisan vendor:publish --provider="OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider" --tag="config"
```

| Key (`config/laravel-mongo-auto-sync.php`) | Env variable | Default | Purpose |
| --- | --- | --- | --- |
| `model_path`, `model_namespace`, `other_models` | | `app/Models`, `App\Models` | Where the console commands look for models. |
| `use_background_sync` | `MONGO_AUTO_SYNC_BACKGROUND_SYNC` | `false` | `true` updates the targets with a queued `SyncTargetJob`. |
| `queue_connection` / `queue_name` | `MONGO_AUTO_SYNC_QUEUE_CONNECTION` / `MONGO_AUTO_SYNC_QUEUE_NAME` | `null` | Queue of `SyncTargetJob` (`null`: the application default). |
| `missing_relationships` | `MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS` | `throw` | A full request without a declared relationship: `throw` an `InvalidRequestException`, or `keep` the stored relationship. |
| `logging` | `MONGO_AUTO_SYNC_LOGGING` | `false` | Log the sync calls at `debug` level. |
| `context_resolver` | | `null` | A `SyncContextResolver` class for tenant databases ([multi-tenancy](docs/4.x/multi-tenancy.md)). |

Every key in detail: [docs/4.x/configuration.md](docs/4.x/configuration.md).

## Quickstart: embedded sync in 4.0+

<!-- The test tests/Console/ConsoleReadmeQuickstartTest.php runs the blocks of this section (marked with "quickstart:" comments) and compares the stored documents with the ones shown here: change both together. -->

A post embeds a copy of its tags, and every tag embeds a copy of its posts. Both sides are `MDModel`s; the copies are "mini" models (`DefaultMini`, keyed by `ref_id`) that declare the fields copied to the other side.

`app/Models/Tag.php`, the target of the post's `tags` (and the source of its own `posts`):

<!-- quickstart:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Tag extends MDModel
{
    protected $items = [
        'name' => [],
        'slug' => [],
    ];

    protected $mongoRelation = [
        'posts' => [
            'type' => 'EmbedsMany',
            'model' => MiniPost::class,        // the copy of a post stored in the tag
            'modelTarget' => Post::class,      // the other side of the relationship
            'methodOnTarget' => 'tags',        // the inverse relationship on Post
            'modelOnTarget' => MiniTag::class, // the copy of this tag stored in the post
        ],
    ];

    public function posts()
    {
        return $this->embedsMany(MiniPost::class);
    }
}
```

`app/Models/Post.php`:

<!-- quickstart:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Post extends MDModel
{
    protected $items = [
        'title' => [],
        'body' => [],
    ];

    protected $mongoRelation = [
        'tags' => [
            'type' => 'EmbedsMany',
            'model' => MiniTag::class,
            'modelTarget' => Tag::class,
            'methodOnTarget' => 'posts',
            'modelOnTarget' => MiniPost::class,
        ],
    ];

    public function tags()
    {
        return $this->embedsMany(MiniTag::class);
    }
}
```

`app/Models/MiniTag.php` and `app/Models/MiniPost.php`, the embedded copies (only these fields are denormalized):

<!-- quickstart:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniTag extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
        'slug' => [],
    ];
}
```

<!-- quickstart:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniPost extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'title' => [],
    ];
}
```

In your controllers, pass the request to the sync methods:

<!-- quickstart:code -->
```php
use App\Models\Post;
use App\Models\Tag;

// POST /tags
$tag = (new Tag)->storeWithSync($request);

// POST /posts
$post = (new Post)->storeWithSync($request);

// PUT /posts/{id}
$post = Post::findOrFail($id)->updateWithSync($request);
```

The request of `POST /tags`. A full request contains every relationship declared in `$mongoRelation`: send `null` (or `""`, `"[]"`) for an empty one.

<!-- quickstart:request-tag -->
```json
{
    "name": "Laravel",
    "slug": "laravel",
    "posts": null
}
```

The request of `POST /posts`. A relationship is sent as a JSON string (as a form field does) with the `ref_id` of each target and the fields of the mini model; `TAG_ID` is the `_id` of the tag:

<!-- quickstart:request-post -->
```json
{
    "title": "Hello MongoDB",
    "body": "First post",
    "tags": "[{\"ref_id\": \"TAG_ID\", \"name\": \"Laravel\", \"slug\": \"laravel\"}]"
}
```

Stored documents after `POST /posts` (`_id` is an `ObjectId`, `ref_id` its hexadecimal string; `created_at` / `updated_at` are left out). The `posts` collection:

<!-- quickstart:stored-post -->
```json
{
    "_id": "POST_ID",
    "title": "Hello MongoDB",
    "body": "First post",
    "tags": [
        {"ref_id": "TAG_ID", "name": "Laravel", "slug": "laravel"}
    ]
}
```

The `tags` collection: the package added the copy of the post to the tag, with no extra code:

<!-- quickstart:stored-tag -->
```json
{
    "_id": "TAG_ID",
    "name": "Laravel",
    "slug": "laravel",
    "posts": [
        {"ref_id": "POST_ID", "title": "Hello MongoDB"}
    ]
}
```

`PUT /posts/{id}` with a new title (the same `tags` value) updates the copy on the tag as well:

<!-- quickstart:request-update -->
```json
{
    "title": "Hello again",
    "body": "First post",
    "tags": "[{\"ref_id\": \"TAG_ID\", \"name\": \"Laravel\", \"slug\": \"laravel\"}]"
}
```

<!-- quickstart:stored-tag-after-update -->
```json
{
    "_id": "TAG_ID",
    "name": "Laravel",
    "slug": "laravel",
    "posts": [
        {"ref_id": "POST_ID", "title": "Hello again"}
    ]
}
```

Sending `"tags": "[]"` removes the post from the tag; `$post->destroyWithSync()` deletes the post and removes its copy from the tag. With `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` the tag reaches the same state once a queue worker has run the `SyncTargetJob` (see [Background sync](#background-sync)).

A full request must contain every relationship declared in `$mongoRelation` (otherwise `InvalidRequestException` is thrown before anything is written, see [UPGRADE-4.0.md](UPGRADE-4.0.md#4-full-requests-must-contain-every-relationship-55)); a form that posts only some fields can use a partial request: `$post->updateWithSync($request, [], ['request_type' => 'partial'])`. A longer walkthrough: [docs/4.x/getting-started.md](docs/4.x/getting-started.md); relationship options: [embedded relationships](docs/4.x/embedded-relationships.md), [inverse sync](docs/4.x/inverse-sync.md), [referenced relationships](docs/4.x/referenced-relationships.md).

## Before and after

The same post and tag models, with the same copies, written by hand with plain laravel-mongodb (`Post` and `Tag` extend `MongoDB\Laravel\Eloquent\Model` with `$guarded = []`, the form posts `tag_ids`):

```php
use App\Models\Post;
use App\Models\Tag;

$copyOfTag = fn (Tag $tag) => ['ref_id' => $tag->id, 'name' => $tag->name, 'slug' => $tag->slug];

// POST /posts: store the post with a copy of its tags, then push a copy of the post into each tag
$tags = Tag::whereIn('id', $request->input('tag_ids', []))->get();
$post = Post::create($request->only('title', 'body') + ['tags' => $tags->map($copyOfTag)->all()]);
Tag::whereIn('id', $tags->modelKeys())->push('posts', ['ref_id' => $post->id, 'title' => $post->title]);

// PUT /posts/{id}: update the post, then pull, push or rewrite its copy on each tag
$post = Post::findOrFail($id);
$before = array_column($post->tags ?? [], 'ref_id');
$tags = Tag::whereIn('id', $request->input('tag_ids', []))->get();
$after = $tags->modelKeys();
$post->update($request->only('title', 'body') + ['tags' => $tags->map($copyOfTag)->all()]);
Tag::whereIn('id', array_values(array_diff($before, $after)))->pull('posts', ['ref_id' => $post->id]);
Tag::whereIn('id', array_values(array_diff($after, $before)))->push('posts', ['ref_id' => $post->id, 'title' => $post->title]);
Tag::whereIn('id', array_values(array_intersect($after, $before)))->update(
    ['$set' => ['posts.$[copy].title' => $post->title]],
    ['arrayFilters' => [['copy.ref_id' => $post->id]]],
);

// DELETE /posts/{id}: remove the copy from each tag, then the post
Tag::whereIn('id', array_column($post->tags ?? [], 'ref_id'))->pull('posts', ['ref_id' => $post->id]);
$post->delete();

// ...and the same again when a tag is renamed (rewrite its copy in every post), for every other relationship,
// in every controller and job that writes these models.
```

With the package, the relationship is declared once in the models (see the [quickstart](#quickstart-embedded-sync-in-40)) and the controllers only call:

```php
$post = (new Post)->storeWithSync($request);              // POST /posts
$post = Post::findOrFail($id)->updateWithSync($request);  // PUT /posts/{id}
Post::findOrFail($id)->destroyWithSync();                 // DELETE /posts/{id}
```

Renaming a tag with `$tag->updateWithSync($request)` rewrites its copy in every post the same way.

## Synchronous vs background (queue) sync

| | Synchronous (default) | Background (`use_background_sync=true`) |
| --- | --- | --- |
| When targets are updated | inside `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` | when a worker runs the queued `SyncTargetJob`: targets are **eventually consistent** |
| What is copied | the request values (non-editable fields: the stored values) and `target_additional_data` | the mini model rebuilt from the **stored** source when the job runs, plus the `target_additional_data` of its request |
| Plain `save()` / `delete()` (no `*WithSync`) | targets are not touched | jobs are dispatched by the observer for relationships whose references or data changed |
| Jobs per operation | none | at most one per relationship (`withCoalescedTargetSync()`); none when nothing changed |
| Inside a transaction | target writes join the transaction | the job is queued at the commit, dropped on rollback (`ShouldQueueAfterCommit`) |
| `destroyWithSync()` and `EmbedsOne` inverses | the source stays in `EmbedsOne` inverses (3.x behaviour) | removed from `EmbedsMany` and `EmbedsOne` targets |
| Concurrent writes of the same source | two concurrent requests can leave the older mini model on a target ([roadmap B](docs/compatibility/roadmap.md#b-concurrency-p1)) | two jobs of the same source are not ordered: the older mini model can win |
| Nested targets (level > 1) | not synchronised | not synchronised |
| Process crash after the source write | n/a (same request) | the owed job is lost: in-memory coalescing, no durable outbox ([design](docs/architecture/durable-sync-delivery.md)) |
| Repair | `mongo-sync:analyse`, `mongo-sync:sync-collection` | same |

Every limit is listed with its workaround in the [Known issues of the CHANGELOG](CHANGELOG.md#known-issues) and in [docs/4.x/known-limitations.md](docs/4.x/known-limitations.md). The full comparison: [docs/4.x/sync-modes.md](docs/4.x/sync-modes.md).

### Background sync

Set `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` and run a worker on the configured connection and queue, for example:

```bash
php artisan queue:work --queue=mongo_auto_sync
```

The job carries ids only, rebuilds the mini model from the stored source when it runs and writes the targets with atomic MongoDB updates, so running it twice gives the same result. Worker setup, retries and failed jobs: [docs/4.x/queue-workers.md](docs/4.x/queue-workers.md); idempotency, ordering and eventual consistency: [docs/4.x/consistency.md](docs/4.x/consistency.md); transactions and `ShouldQueueAfterCommit`: [docs/4.x/transactions.md](docs/4.x/transactions.md) and [UPGRADE-4.0.md](UPGRADE-4.0.md#5-background-sync-opt-in). How targets are looked up and written (global scopes, chunking, `ConstrainedWriteMissedException`) and how model events fire: [UPGRADE-4.1.md](UPGRADE-4.1.md#4-target-writes), [UPGRADE-4.1.md](UPGRADE-4.1.md#3-model-events-and-cancelled-operations) and [docs/4.x/consistency.md](docs/4.x/consistency.md).

### Disabling target sync for one operation

Write a source (and its own embedded and referenced relationships) without touching or scheduling the targets of that operation:

```php
$post->updateWithSync($request, [], ['sync_targets' => false]);
$post->destroyWithSync(false);   // the post is deleted; its copies and referenced children are left as they are

$post->withoutTargetSync(function (Post $post) {
    $post->title = 'Draft';
    $post->save();               // no target write, no SyncTargetJob for this instance
});
```

It does not cancel jobs queued by earlier operations. Details: [docs/4.x/sync-modes.md](docs/4.x/sync-modes.md).

## Benchmarks

Embedding trades write cost for read cost, so the useful question is how much each side moves. The benchmark compares five ways to store the same blog (posts, categories, tags, users) in the demo application [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog), measured with `php artisan blog:benchmark`:

- MySQL with Eloquent;
- MongoDB with laravel-mongodb and referenced documents;
- MongoDB with this package, synchronous sync;
- MongoDB with this package, background sync on a queue;
- MongoDB with hand-written denormalization.

<!-- benchmark-summary:start -->
_Benchmark results pending: see [BENCHMARK.md](BENCHMARK.md)._
<!-- benchmark-summary:end -->

Method, environment, every scenario and how to reproduce the run: [BENCHMARK.md](BENCHMARK.md). Performance guidance for your own models: [docs/4.x/performance.md](docs/4.x/performance.md).

## Architecture

- **Source**: the `MDModel` you write (a `Post`). Its `$mongoRelation` declares each relationship: `type` (`EmbedsOne`, `EmbedsMany`, `HasOne`, `HasMany`), the embedded `model`, and for an inverse relationship the `modelTarget`, `methodOnTarget` and `modelOnTarget`.
- **Mini models**: `DefaultMini` subclasses (`MiniTag`, `MiniPost`) list the fields that are copied; each copy carries the `ref_id` of its original.
- **Targets**: the documents on the other side of an inverse relationship (the tags of a post). After the source is written, the package adds, rewrites or removes the source's mini model in the target's `methodOnTarget` array (`EmbedsMany`) or field (`EmbedsOne`) with atomic updates, filtered by the target's id and global scopes.
- **Synchronous path**: the sync methods do it inside the call, in the same transaction when one is open.
- **Background path**: the `MongoAutoSyncObserver`, registered on every `MDModel`, dispatches one `SyncTargetJob` per changed relationship when the model is saved or deleted; the job reloads the source and updates the targets.

Nested targets (the targets of a target) are not synchronised. More: [docs/4.x/inverse-sync.md](docs/4.x/inverse-sync.md) and [docs/4.x/api-reference.md](docs/4.x/api-reference.md).

## Documentation

The 4.x documentation lives in this repository and is versioned with the code. Start from the [documentation index](docs/4.x/README.md):

- [Getting started](docs/4.x/getting-started.md), [installation](docs/4.x/installation.md), [configuration](docs/4.x/configuration.md)
- [Embedded relationships](docs/4.x/embedded-relationships.md), [referenced relationships](docs/4.x/referenced-relationships.md), [inverse sync](docs/4.x/inverse-sync.md)
- [Synchronous vs background sync](docs/4.x/sync-modes.md), [queue workers](docs/4.x/queue-workers.md), [transactions](docs/4.x/transactions.md), [consistency](docs/4.x/consistency.md)
- [Multi-tenancy](docs/4.x/multi-tenancy.md), [error handling](docs/4.x/error-handling.md), [console commands](docs/4.x/console-commands.md), [performance](docs/4.x/performance.md)
- [Security](docs/4.x/security.md), [troubleshooting](docs/4.x/troubleshooting.md), [known limitations](docs/4.x/known-limitations.md), [compatibility](docs/4.x/compatibility.md)
- [API reference](docs/4.x/api-reference.md), [migration from 3.x to 4.x](docs/4.x/migration-3x-to-4x.md)

The external site https://docs.offlineagency.com/laravel-mongo-auto-sync/ documents **3.x only** (`jenssegers/mongodb`, Laravel 5.x - 8.x) and shows an outdated Composer name: do not use it for 4.x.

### Console commands

| Command | What it does |
| --- | --- |
| `php artisan mongo-sync:check-config` | Validates the model configurations and relationships. |
| `php artisan mongo-sync:analyse [--fix]` | Checks that every embedded reference points to a target that embeds the source back; `--fix` queues a `SyncTargetJob` for each missing back reference. |
| `php artisan mongo-sync:sync-collection "App\Models\Post"` | Dispatches a `SyncTargetJob` for every document of a model. |
| `php artisan mongo-sync:benchmark "App\Models\Post" 100 [--force]` | Times insert, read, update and delete of `count` temporary documents of a model, then removes them. |
| `php artisan drop:collection {collection_name} [--force]` | Destroys every document of a model with `destroyWithSync()`. |
| `php artisan model-doc:generate {collection_name}` | Generates the PHPDoc of a model. |

`mongo-sync:benchmark` and `drop:collection` run only in the `local` and `testing` environments unless `--force` is passed. Exit codes, batching and the exact repair rules: [docs/4.x/console-commands.md](docs/4.x/console-commands.md).

When something does not sync, set `MONGO_AUTO_SYNC_LOGGING=true`, check that a worker runs when background sync is on, and run `mongo-sync:check-config`: see [troubleshooting](docs/4.x/troubleshooting.md) and the package exceptions in [error handling](docs/4.x/error-handling.md).

## Testing and quality

```bash
composer test         # Pest
composer stan         # PHPStan, level max
composer lint:check   # Pint
```

The tests need a MongoDB server (`MONGO_HOST`, `MONGO_PORT`, `MONGO_DATABASE`); transaction tests run only on a replica set. CI runs the suite on the [compatibility matrix](#compatibility) with `--coverage --min=100` on one cell, PHPStan at level max and Pint on pushes to `master` and `develop` and on pull requests. The quickstart above is executed by `tests/Console/ConsoleReadmeQuickstartTest.php`, and every relative link of the documentation is checked by `tests/Console/ConsoleDocsLinksTest.php`.

## Upgrade

- From 3.x: [UPGRADE-4.0.md](UPGRADE-4.0.md) (driver, namespaces, removed methods, exceptions, full requests), then [UPGRADE-4.1.md](UPGRADE-4.1.md); summary in [docs/4.x/migration-3x-to-4x.md](docs/4.x/migration-3x-to-4x.md).
- From 4.0: [UPGRADE-4.1.md](UPGRADE-4.1.md) (dependency floors, scoped target writes, model events, console commands).
- Every change: [CHANGELOG.md](CHANGELOG.md). Open proposals: [docs/compatibility/roadmap.md](docs/compatibility/roadmap.md).

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security

If you discover a security issue, please email support@offlineagency.com instead of using the issue tracker. Security notes for applications using the package: [docs/4.x/security.md](docs/4.x/security.md).

## Credits

- [Giacomo Fabbian](https://github.com/Giacomo92)
- [All Contributors](https://github.com/offline-agency/laravel-mongo-auto-sync/graphs/contributors)

## About us

Offline Agency is a web design agency based in Padua, Italy. You'll find an overview of our projects [on our website](https://offlineagency.it/#home).

## License

The MIT License (MIT). Please see the [License File](LICENSE.md) for more information.
