# Laravel MongoDB Auto Sync — automatic denormalized copy synchronization

In MongoDB you make a page fast by embedding copies of related documents: a post stores the name of its tags, a tag stores the titles of its posts, a contract stores a summary of its client. Every copy must then change when its original changes, be added when a relationship is created and be removed when it is broken or deleted. This package does that for Laravel: you declare each relationship and its inverse once, and the package keeps the copies on both sides in sync, in the same request or on a Laravel queue.

It **extends [mongodb/laravel-mongodb](https://github.com/mongodb/laravel-mongodb)**: your models stay laravel-mongodb Eloquent models and your reads stay plain queries. It is not a replacement ORM, not a backup tool, and not SQL↔MongoDB replication.

Why not only laravel-mongodb's own `embedsOne()` / `embedsMany()`? They store an embedded document inside its parent, which is exactly the right storage; but each embedded copy is an independent value. Nothing links the tag copy inside a post to the tag document, so renaming the tag, deleting a post, or moving a post to another tag leaves stale copies behind unless your code finds and rewrites every one of them, for every relationship and every place that writes.

[![CI](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/workflows/build-ci.yml/badge.svg?branch=master)](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/workflows/build-ci.yml)
[![Coverage](https://img.shields.io/codecov/c/github/offline-agency/laravel-mongo-auto-sync/master)](https://app.codecov.io/gh/offline-agency/laravel-mongo-auto-sync)
[![Latest Stable Version](https://img.shields.io/packagist/v/offline-agency/laravel-mongo-auto-sync)](https://packagist.org/packages/offline-agency/laravel-mongo-auto-sync)
[![Total Downloads](https://img.shields.io/packagist/dt/offline-agency/laravel-mongo-auto-sync)](https://packagist.org/packages/offline-agency/laravel-mongo-auto-sync/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/offline-agency/laravel-mongo-auto-sync/php)](composer.json)
[![Laravel version](https://img.shields.io/packagist/dependency-v/offline-agency/laravel-mongo-auto-sync/laravel/framework?label=laravel)](composer.json)
[![License](https://img.shields.io/github/license/offline-agency/laravel-mongo-auto-sync)](LICENSE.md)

This README documents **4.x**. Full documentation: [docs/4.x](docs/4.x/README.md).

## Before and after

Renaming a post means rewriting its copy in every tag. With plain laravel-mongodb you write it by hand, for this operation and for every other one:

<details>
<summary>The plain laravel-mongodb models and data used by this snippet</summary>

<!-- example:readme-before:model -->
```php
<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Post extends Model
{
    protected $guarded = [];
}
```

<!-- example:readme-before:model -->
```php
<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Tag extends Model
{
    protected $guarded = [];
}
```

<!-- example:readme-before:run -->
```php
use App\Models\Post;
use App\Models\Tag;

$tag = Tag::create(['name' => 'Laravel', 'slug' => 'laravel', 'posts' => []]);
$post = Post::create(['title' => 'Hello MongoDB', 'tags' => [['ref_id' => $tag->id, 'name' => 'Laravel', 'slug' => 'laravel']]]);
Tag::where('id', $tag->id)->push('posts', ['ref_id' => $post->id, 'title' => $post->title]);
```

</details>

<!-- example:readme-before:run -->
```php
// before: plain laravel-mongodb
$post->update(['title' => 'Hello again']);
Tag::whereIn('id', array_column($post->tags, 'ref_id'))->update(
    ['$set' => ['posts.$[copy].title' => $post->title]],
    ['arrayFilters' => [['copy.ref_id' => $post->id]]],
);
// ...plus $push when a tag is added, $pull when one is removed or the post is deleted,
// and the same again when a tag is renamed, in every controller, job and import that writes.
```

<details>
<summary>The tag after the update</summary>

<!-- example:readme-before:stored tags -->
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

</details>

With this package the relationship is declared once in the models ([quickstart](#five-minute-quickstart)), and the same update, the create, the move and the delete are one call each:

```php
// after: laravel-mongo-auto-sync
$post = Post::findOrFail($id)->updateWithSync($request);
```

Both snippets are executed by the test suite: `tests/Docs/ExamplesTest.php` runs the first one, `tests/Console/ConsoleReadmeQuickstartTest.php` runs the quickstart.

## What it solves

- **Inverse embedded relationships** (`EmbedsOne`, `EmbedsMany`): when a document stores a copy of another document, the other document can store a copy back, and both stay in sync on create, update, move and delete.
- **Selected fields only**: small "mini" models (`DefaultMini`) list the fields that are copied, so a tag holds a post's title, not its body.
- **Synchronous or queued propagation**: by default the copies are written before `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` return; with background sync a queued `SyncTargetJob` writes them (eventual consistency, idempotent, one job per relationship and operation).
- **No hand-written observers**: the `$push` / `$pull` / `$set` code for every relationship and edge case is replaced by a declaration.
- **Referenced children** (`HasOne` / `HasMany`) written through their parent, with ownership checks, optimistic revisions and optional MongoDB transactions.
- **Operations**: console commands to check the configuration, find broken copies and re-sync a collection; tenant databases through a `SyncContext` resolver.

Writes do more work so that reads touch one document. It fits read-heavy pages: catalogues, blogs, dashboards, APIs for mobile apps.

## When not to use it

- **Most writes bypass Laravel** (other services, imports through the MongoDB shell): only the package's sync methods (and, in background mode, Eloquent saves) propagate. Consider MongoDB change streams.
- **Plain `save()` everywhere**: in the default synchronous mode a plain `save()`, `update()` or `delete()` changes the document only; the copies follow only through `storeWithSync()`, `updateWithSync()` and `destroyWithSync()`. Background mode also reacts to plain Eloquent saves and deletes.
- **Copies of copies**: nested targets (level 2) are not synchronised.
- **Unbounded or fast-changing relationships**: a tag embedding a million posts, or a price that changes every second, are better served by references and a query.
- **You need history**: snapshots that must never change (an order line) are declared without a target; event sourcing fits audit trails better.

Side-by-side comparison with hand-written observers, `$lookup`, change streams, event sourcing and SQL projections: [docs/4.x/alternatives.md](docs/4.x/alternatives.md).

## Requirements

| Requirement | Version |
| --- | --- |
| PHP | ^8.4 (tested: 8.4, 8.5, 8.6) |
| `laravel/framework` | ^12.77 \| ^13.46 |
| `mongodb/laravel-mongodb` | ^5.12.2 |
| `ext-mongodb` | ^2.5.10 |
| MongoDB server | 7.0 and 8.0 standalone, 8.0 replica set (tested); transactions need a replica set or a sharded cluster |

## Installation

```bash
composer require offline-agency/laravel-mongo-auto-sync
```

The service provider is registered by package discovery. Configure the `mongodb` connection as described by [mongodb/laravel-mongodb](https://www.mongodb.com/docs/drivers/php/laravel-mongodb/current/). Publishing the configuration is optional:

```bash
php artisan vendor:publish --provider="OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider" --tag="config"
```

| Key (`config/laravel-mongo-auto-sync.php`) | Env variable | Default | Purpose |
| --- | --- | --- | --- |
| `use_background_sync` | `MONGO_AUTO_SYNC_BACKGROUND_SYNC` | `false` | `true`: a queued `SyncTargetJob` writes the copies (a worker is required). |
| `queue_connection` | `MONGO_AUTO_SYNC_QUEUE_CONNECTION` | `null` | Queue connection of `SyncTargetJob` (`null`: the application default). |
| `queue_name` | `MONGO_AUTO_SYNC_QUEUE_NAME` | `null` | Queue of `SyncTargetJob` (`null`: the connection's default queue). |
| `missing_relationships` | `MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS` | `throw` | A full request without a declared relationship: `throw` an `InvalidRequestException`, or `keep` the stored relationship. |
| `clean_embeds_one_targets` (Unreleased) | `MONGO_AUTO_SYNC_CLEAN_EMBEDS_ONE_TARGETS` | `false` | `true`: the synchronous path also removes the source from the `EmbedsOne` targets it stops referencing and when it is deleted, as the background path does. |
| `durable_sync`, `outbox.*` (Unreleased) | `MONGO_AUTO_SYNC_DURABLE_SYNC` | `false` | `'outbox'`: background sync records transactional outbox intents applied by `mongo-sync:outbox` (replica set); `'outbox_best_effort'` also on a standalone server, without atomicity ([durable background sync](docs/4.x/durable-sync.md)). |
| `limits.*` (Unreleased) | | `null` (unlimited) | Opt-in growth limits checked before the first write ([operations runbook](docs/4.x/operations.md#growth-limits)). |
| `change_streams.*` (Unreleased) | | no models | Allowlist, state and failure collections, failure policy, lease, retries and logging of `mongo-sync:watch` ([change streams](docs/4.x/change-streams.md)). |
| `nested_targets.*` (Unreleased, experimental) | `MONGO_AUTO_SYNC_NESTED_TARGETS` | disabled | Declared copies inside the embedded documents of a target ([nested targets](docs/4.x/nested-targets.md)). |
| `logging` | `MONGO_AUTO_SYNC_LOGGING` | `false` | Log the sync calls at `debug` level (no request values). |
| `context_resolver` | | `null` | A `SyncContextResolver` class for tenant databases selected at runtime ([multi-tenancy](docs/4.x/multi-tenancy.md)). |
| `model_path`, `model_namespace` | | `app/Models`, `App\Models` | Where the console commands look for models. |
| `other_models` | | `['user' => ...]` | Extra models for the console commands, outside `model_path` (only their `model_namespace` is read). |

Every key in detail: [docs/4.x/configuration.md](docs/4.x/configuration.md). Installation notes: [docs/4.x/installation.md](docs/4.x/installation.md).

## Five-minute quickstart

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

Stored documents after `POST /posts` (`_id` is an `ObjectId`, `ref_id` its hexadecimal string; `created_at` / `updated_at` and the sync bookkeeping fields `_sync_revision`, `_sync_epoch` and `_sync_refs` are left out, see [concurrency](docs/4.x/concurrency.md)). The `posts` collection:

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

Sending `"tags": "[]"` removes the post from the tag; `$post->destroyWithSync()` deletes the post and removes its copy from the tag. With `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` the tag reaches the same state once a queue worker has run the `SyncTargetJob` (see [Sync and queue setup](#sync-and-queue-setup)).

Rules worth knowing from the start:

- A full request contains every item of `$items` and every relationship of `$mongoRelation`; otherwise `InvalidRequestException` (`Error - 'body' attribute not found in the request.`, `Missing relationship 'tags' in the request.`) is thrown before anything is written.
- A form that posts only some fields uses a partial request: `$post->updateWithSync($request, [], ['request_type' => 'partial'])`.
- A relationship is sent as a JSON **string**, and each object carries every field of the mini model, `ref_id` included. The post stores the copy the request sends; the package does not look the tag up.

Next: [getting started](docs/4.x/getting-started.md), [embedded relationships](docs/4.x/embedded-relationships.md), [inverse embedded relationship synchronization](docs/4.x/inverse-embedded-relationship-sync.md), [referenced relationships](docs/4.x/referenced-relationships.md).

## Sync and queue setup

| | Synchronous (default) | Background (`MONGO_AUTO_SYNC_BACKGROUND_SYNC=true`) |
| --- | --- | --- |
| Who writes the copies | the `*WithSync()` call, before it returns | a queue worker running `SyncTargetJob` |
| Consistency | current when the call returns | **eventually consistent** |
| Plain `save()` / `delete()` | copies not touched | the package's Eloquent observer queues a job when references or copied fields changed |
| `destroyWithSync()` and `EmbedsOne` inverses | not cleared (3.x behaviour); cleared with `clean_embeds_one_targets=true` (Unreleased) | cleared |
| Concurrent writes of the same source | the newest state wins: target writes are conditional on the source revision (Unreleased, [concurrency](docs/4.x/concurrency.md)) | same: a delayed, reordered or retried job never overwrites a newer copy nor adds back a removed one |
| Inside a transaction | copy writes join it | the job is queued at commit, dropped on rollback |
| Process crash after the source write | n/a | the owed job is lost, unless the opt-in outbox is on (Unreleased, [durable background sync](docs/4.x/durable-sync.md)) |
| Nested targets (level > 1) | not synchronised, unless declared (Unreleased, experimental: [nested targets](docs/4.x/nested-targets.md)) | same |
| Requires | nothing | a running worker |

To queue the copies, set the variables and run a worker on the same connection and queue:

```dotenv
MONGO_AUTO_SYNC_BACKGROUND_SYNC=true
MONGO_AUTO_SYNC_QUEUE_CONNECTION=redis
MONGO_AUTO_SYNC_QUEUE_NAME=mongo_auto_sync
```

```bash
php artisan queue:work redis --queue=mongo_auto_sync --tries=3
```

Without `MONGO_AUTO_SYNC_QUEUE_NAME` the jobs go to the connection's default queue. Keep the worker alive with Supervisor, systemd or Horizon, run `php artisan queue:restart` after each deploy, and watch `failed_jobs`: the job carries ids only and rebuilds the copy from the stored document, so `queue:retry` is safe.

To skip the copies for one operation: `$post->updateWithSync($request, [], ['sync_targets' => false])`, `$post->destroyWithSync(false)` or `$post->withoutTargetSync(fn () => ...)`.

Guides: [synchronous vs background sync](docs/4.x/sync-modes.md), [queue-backed synchronization, step by step](docs/4.x/queued-denormalized-sync.md), [queue workers](docs/4.x/queue-workers.md), [consistency](docs/4.x/consistency.md), [transactions](docs/4.x/transactions.md).

## Real benchmarks

Embedding trades write cost for read cost, so the useful question is how much each side moves. The comparison runs in the demo application [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog) (`php artisan blog:benchmark`) on the same blog data stored five ways: MySQL with Eloquent; MongoDB with referenced documents; MongoDB with this package, synchronous; the same with background sync; MongoDB with hand-written denormalization.

<!-- benchmark-summary:start -->
Measured with laravel-mongo-auto-sync v4.1.0 on 2026-12-15 (GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), Intel(R) Xeon(R) 6975P-C), 1,000 articles, 20 categories, 2 links per article, 100 measured samples x 5 repetitions per operation; one PHP client, wall-clock time of the call. Source: [docs/benchmarks/v4.1.0-smoke.json](docs/benchmarks/v4.1.0-smoke.json).

p50 / p95 per call:

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.62 / 0.78 ms | 0.77 / 0.92 ms | 0.37 / 0.46 ms | 0.38 / 0.47 ms | 0.40 / 0.48 ms |
| Category page, first 10 | 1.33 / 1.66 ms | 1.13 / 1.43 ms | 0.76 / 1.01 ms | 0.75 / 1.02 ms | 0.86 / 1.03 ms |
| Category detail, all its articles | 0.93 / 1.34 ms | 2.43 / 4.07 ms | 1.90 / 2.97 ms | 1.91 / 2.97 ms | 1.94 / 3.00 ms |
| Create article | 1.83 / 2.27 ms | 0.74 / 0.89 ms | 11.55 / 15.95 ms | 6.44 / 8.29 ms | 2.71 / 3.43 ms |
| Rename article | 0.97 / 1.28 ms | 0.43 / 0.51 ms | 8.76 / 13.05 ms | 2.96 / 3.55 ms | 1.77 / 2.41 ms |
| Move to another category | 0.85 / 1.15 ms | 0.54 / 0.62 ms | 14.39 / 20.68 ms | 6.90 / 9.16 ms | 2.54 / 3.56 ms |
| Rename category | 0.90 / 1.21 ms | 0.41 / 0.49 ms | 19.13 / 31.48 ms | 7.63 / 11.40 ms | 4.14 / 6.84 ms |
| Delete article | 0.84 / 1.09 ms | 0.70 / 0.84 ms | 6.57 / 9.31 ms | 2.24 / 2.67 ms | 2.28 / 3.06 ms |

How to read it:

- AutoSync queue is the time of the call only: the copies are written later by a worker. Until every copy is written (end-to-end consistency) a category rename took 29.86 ms at p50; [BENCHMARK.md](BENCHMARK.md) has the consistency time of every write. Queueing moves the work, it does not remove it.
- Database commands per call (p50): article detail MySQL 2, MongoDB refs 2, AutoSync sync 1, AutoSync queue 1, Manual copies 1; category rename MySQL 1, MongoDB refs 1, AutoSync sync 6, AutoSync queue 4, Manual copies 2. Embedded copies save the second query of a read and pay one more update per document that holds a copy when a copied field changes; whether that pays off depends on the operation and the size, as the table shows.
- One machine per run, one client, no concurrency: the numbers compare designs, they do not predict your production latency. Every run checks that the five implementations return the same data and keep both directions of every link consistent.
- v4.1.0 does not keep the order of an EmbedsMany list when a copied source changes (the copy moves to the end; fixed in the Unreleased version): the run counted AutoSync sync 4993, AutoSync queue 4993 order-only differences, checked with `--link-order=unordered`.
<!-- benchmark-summary:end -->

Fairness rules, environment and how to reproduce the run: [BENCHMARK.md](BENCHMARK.md). Figures are published only from committed result files. The package's own `mongo-sync:benchmark` command is a CRUD diagnostic for one model, not this comparison. Guidance for your own models: [docs/4.x/performance.md](docs/4.x/performance.md).

## Compatibility and limits

| Package | PHP | Laravel | `mongodb/laravel-mongodb` | `ext-mongodb` |
| --- | --- | --- | --- | --- |
| 4.1 | ^8.4 (tested: 8.4, 8.5, 8.6) | ^12.77 \| ^13.46 | ^5.12.2 | ^2.5.10 |
| 4.0 | ^8.4 (tested: 8.4, 8.5, 8.6) | 12.69+ / 13.30+ | 5.12.2+ | 2.4+ |
| 2.x / 3.x (legacy) | 7.4+ | 5.x - 8.x | `jenssegers/mongodb` | |

CI ([build-ci.yml](.github/workflows/build-ci.yml)) runs the suite on PHP 8.4, 8.5 and 8.6 with Laravel 12 and 13 (except PHP 8.6 with Laravel 13) on MongoDB 7.0 and 8.0, plus the lowest allowed versions, the exact `mongodb/laravel-mongodb` 5.12.2 reference and a MongoDB 8.0 replica set for transactions. Recorded runs: [docs/compatibility/test-matrix.md](docs/compatibility/test-matrix.md).

Limits to know before you adopt it:

- One level of targets: copies of copies are not synchronised (Unreleased, experimental: declared [nested targets](docs/4.x/nested-targets.md)).
- Plain `save()` / `delete()` propagate only in background mode; raw queries never do.
- In synchronous mode, deleting or unlinking a source does not clear `EmbedsOne` inverses (unless `clean_embeds_one_targets` is on, Unreleased).
- Concurrent writes (or jobs) of the same source are not ordered; on 4.1 the last one wins (Unreleased: the newest state wins, [concurrency](docs/4.x/concurrency.md)).
- No durable outbox in background mode on 4.1 (Unreleased: an opt-in transactional outbox, [durable background sync](docs/4.x/durable-sync.md)); repair with `mongo-sync:analyse --fix` or `mongo-sync:sync-collection`.
- The source stores the copy the request sends; validate relationship payloads in your application ([security](docs/4.x/security.md)).

Every limit with its workaround: [docs/4.x/known-limitations.md](docs/4.x/known-limitations.md) and the [Known issues of the CHANGELOG](CHANGELOG.md#known-issues).

## Docs

The 4.x documentation lives in this repository and is versioned with the code: [documentation index](docs/4.x/README.md).

- Start: [getting started](docs/4.x/getting-started.md), [installation](docs/4.x/installation.md), [configuration](docs/4.x/configuration.md), [FAQ](docs/4.x/faq.md)
- Guides by task: [inverse embedded relationship synchronization](docs/4.x/inverse-embedded-relationship-sync.md), [queue-backed denormalized document synchronization](docs/4.x/queued-denormalized-sync.md), [denormalized read models](docs/4.x/denormalized-read-models.md), [EmbedsOne and EmbedsMany propagation](docs/4.x/embedsone-embedsmany-propagation.md), [alternatives](docs/4.x/alternatives.md)
- Reference: [embedded relationships](docs/4.x/embedded-relationships.md), [inverse sync](docs/4.x/inverse-sync.md), [referenced relationships](docs/4.x/referenced-relationships.md), [sync modes](docs/4.x/sync-modes.md), [multi-tenancy](docs/4.x/multi-tenancy.md), [API reference](docs/4.x/api-reference.md)
- Operations: [queue workers](docs/4.x/queue-workers.md), [console commands](docs/4.x/console-commands.md), [performance](docs/4.x/performance.md), [troubleshooting](docs/4.x/troubleshooting.md), [error handling](docs/4.x/error-handling.md)

The external site https://docs.offlineagency.com/laravel-mongo-auto-sync/ documents **3.x only** (`jenssegers/mongodb`, Laravel 5.x - 8.x) and shows an outdated Composer name: do not use it for 4.x.

### Console commands

| Command | What it does |
| --- | --- |
| `php artisan mongo-sync:check-config` | Validates the `$mongoRelation` declarations (types, models, target keys). |
| `php artisan mongo-sync:analyse [--fix] [--deep] [--dry-run] [--format=json]` | Finds references whose target does not embed the source back; `--fix` queues a `SyncTargetJob` for each. `--deep`, `--dry-run`, scope options and JSON output: Unreleased ([operations runbook](docs/4.x/operations.md)). |
| `php artisan mongo-sync:sync-collection "App\Models\Post" [--dry-run]` | Queues a `SyncTargetJob` for every document of a model, in either sync mode (it adds and rewrites copies, it does not remove them). |
| `php artisan mongo-sync:benchmark "App\Models\Post" 100 [--payload=1024] [--force]` | CRUD diagnostic: times insert, a batched read (averaged per query, Unreleased), update and delete of temporary documents of a model. |
| `php artisan mongo-sync:outbox` (Unreleased) | Applies the outbox intents of [durable background sync](docs/4.x/durable-sync.md). |
| `php artisan mongo-sync:watch` (Unreleased) | Syncs writes made outside the package from a change stream; `--wait`, `--memory`, `--status` ([change streams](docs/4.x/change-streams.md)). |
| `php artisan drop:collection Post [--force]` | Destroys every document of the model with `destroyWithSync()`. The argument is the model's class base name. |
| `php artisan model-doc:generate Post` | Prints a PHPDoc block for the model (argument: the class base name). |

`mongo-sync:benchmark` and `drop:collection` run only in the `local` and `testing` environments unless `--force` is passed. Details and exit codes: [docs/4.x/console-commands.md](docs/4.x/console-commands.md).

Package exceptions extend `MongoAutoSyncException`: `InvalidRequestException`, `InvalidConfigurationException`, `InvalidRelationshipException`, `ModelNotFoundException` (console commands only, not Eloquent's), `SyncContextException`, `ReferencedConflictException` and `ConstrainedWriteMissedException`; Unreleased: `DurableSyncException`, `SyncLimitExceededException`, `ChangeStreamResyncRequiredException`, `ChangeStreamLeaseException`, `NestedTargetBudgetExceededException` ([error handling](docs/4.x/error-handling.md)).

## Quality and support

```bash
composer test          # Pest, against a MongoDB server (MONGO_HOST, MONGO_PORT, MONGO_DATABASE)
composer stan          # PHPStan, level max
composer lint:check    # Pint
composer docs:check    # documentation checks
```

- CI enforces 100% line coverage, PHPStan at level max and Pint on every pull request; transaction tests run on a replica set.
- The README quickstart and the examples of the 4.x guides are executed by the test suite, and every relative documentation link is checked.
- Questions and bugs: [GitHub issues](https://github.com/offline-agency/laravel-mongo-auto-sync/issues). When something does not sync, start with `MONGO_AUTO_SYNC_LOGGING=true`, `php artisan mongo-sync:check-config` and [troubleshooting](docs/4.x/troubleshooting.md).
- Contributing: [CONTRIBUTING.md](CONTRIBUTING.md). Demo application: [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog).

## Upgrade, security, license

- **Upgrade** from 3.x: [UPGRADE-4.0.md](UPGRADE-4.0.md), then [UPGRADE-4.1.md](UPGRADE-4.1.md) (summary: [migration from 3.x to 4.x](docs/4.x/migration-3x-to-4x.md)). From 4.0: [UPGRADE-4.1.md](UPGRADE-4.1.md). Every change: [CHANGELOG.md](CHANGELOG.md); open proposals: [roadmap](docs/compatibility/roadmap.md).
- **Security**: report vulnerabilities privately to support@offlineagency.com, not in the issue tracker. What the package validates and what it leaves to your application: [docs/4.x/security.md](docs/4.x/security.md).
- **License**: MIT, see [LICENSE.md](LICENSE.md).

Created by [Offline Agency](https://offlineagency.it/), a web agency in Padua, Italy; maintained by [Giacomo Fabbian](https://github.com/Giacomo92) and [all contributors](https://github.com/offline-agency/laravel-mongo-auto-sync/graphs/contributors).
