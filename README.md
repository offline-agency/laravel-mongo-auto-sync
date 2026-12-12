# Laravel MongoDB Auto Sync: automatic sync of embedded relationships and denormalized copies
[![Latest Stable Version](https://poser.pugx.org/offline-agency/laravel-mongo-auto-sync/v/stable)](https://packagist.org/packages/offline-agency/laravel-mongo-auto-sync)
[![Total Downloads](https://img.shields.io/packagist/dt/offline-agency/laravel-mongo-auto-sync.svg?style=flat-square)](https://packagist.org/packages/offline-agency/laravel-mongo-auto-sync)
[![Build Status](https://img.shields.io/github/actions/workflow/status/offline-agency/laravel-mongo-auto-sync/build-ci.yml)](https://github.com/offline-agency/laravel-mongo-auto-sync/actions)
[![MIT Licensed](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)

`offline-agency/laravel-mongo-auto-sync` keeps the **denormalized copies** of your [MongoDB](https://www.mongodb.com) documents in sync in [Laravel](https://laravel.com/) projects. You declare an `EmbedsOne` / `EmbedsMany` relationship and its **inverse embedded relationship** once; every `storeWithSync()`, `updateWithSync()` and `destroyWithSync()` then writes the source and updates (or removes) its embedded copy on every target document, **synchronously or in the background on a Laravel queue**.
At low level all CRUD operations are handled by [mongodb/laravel-mongodb](https://github.com/mongodb/laravel-mongodb) (Laravel MongoDB).

This README documents **4.x**. Start with the [quickstart](#quickstart-embedded-sync-in-40), then the [4.x documentation index](docs/4.x/README.md).

## Features
- Automatic sync of denormalized (embedded) copies between collections after every write
    - `EmbedsOne` & `EmbedsMany`, with the inverse embedded relationship kept up to date on the target
    - synchronous by default, or queued background sync (`SyncTargetJob`) with eventual consistency
    
#### Example without our package
  
  ``` php
  //create a new Article with title "Game of Thrones" with Category "TV Series"
  //assign data to $article       
  $article->save();
  /*
  Article::class {
    'title' => 'Game of Thrones',
    'category' => Category::class {
        'name' => 'TV Series'
     }
  }
  */
  
  //Retrieve 'TV Series' category
  $category = Category::where('name', 'TV Series')->first();
  /*
    Category::class {
        'name' => 'Game of Thrones',
        'articles' => null
    }
  */ 
  ```
  
The sub document article has not been updated with the new article. So you will need some extra code to write in order to see the new article it in the category page. The number of sync depends on the number of the relationships and on the number of the entry in every single EmbedsMany relationships.
  
Total updates = ∑ (entry in all EmbedsMany relationships) + ∑ (EmbedsOne relationships)
  
As you can see the lines of extra code can rapidly increase, and you will write many redundant code.
 
#### Example with our package
  
  ``` php
  //create a new Article with title "Game of Thrones" with Category "TV Series"
  $article->storeWithSync($request);
  /*
  Article::class {
    'title' => 'Game of Thrones',
    'category' => Category::class {
        'name' => 'TV Series'
    }
  }
   */
  //Retrieve 'TV Series' category
  $category = Category::where('name', 'TV Series')->first();   
 /*
  Category::class {
    'name' => 'Game of Thrones',
    'articles' => Article::class {
        'title' => 'Game of Thrones'
    }
  }
  */ 
  ```
The sub document article has been updated with the new article, with no need of extra code :tada: 


You can see the new article on the category page because the package synchronizes the information for you by reading the Model Setup.
  
**These example can be applied for all write operations on the database.**
- Referenced sub documents (`HasOne` / `HasMany`): see [docs/referenced-relationships.md](docs/referenced-relationships.md)
- Handle sub document as Model in order to exploit Laravel ORM support during write operation (without sync feature) [TO BE TEST] 
- Handle referenced sub document as Model in order to exploit Laravel ORM support during write operation (without sync feature) [TO DO] 
- Advance cast field support

## Use cases
- Blog: see demo [here](https://github.com/offline-agency/laravel-mongodb-blog)
- Ecommerce
- API System for mobile application o for generated static site
- Any projects that require fast read operations and (slow) write operations that can be run on background

## Installation

```bash
composer require offline-agency/laravel-mongo-auto-sync
```
### Laravel version Compatibility

| Laravel     | PHP    | Package     |
| ----------- | ------ | ----------- |
| 12.77+ / 13.46+ | 8.4, 8.5, 8.6 | 4.1     |
| 12.69+ / 13.30+ | 8.4, 8.5, 8.6 | 4.0     |
| 5.x - 8.x   | ≥ 7.4  | 2.x / 3.x   |

PHP 8.6 is tested with Laravel 12 only: Pest does not support PHP 8.6 with Laravel 13 yet.

Package 4.1 requires `laravel/framework` ^12.77 | ^13.46, `mongodb/laravel-mongodb` ^5.12.2 and `ext-mongodb` ^2.5.10 (with `mongodb/mongodb` 2.4.2 or later), and is tested on MongoDB 7.0 and 8.0 standalone and on a MongoDB 8.0 replica set. Each floor is the first release without a published security advisory (checked on 2026-12-11). 4.0.0 required `laravel/framework` ^12.69 | ^13.30 and `ext-mongodb` ^2.4. Details and the exact verified combinations: [docs/compatibility](docs/compatibility/test-matrix.md).

Upgrading from 3.x? Read [UPGRADE-4.0.md](UPGRADE-4.0.md), then [UPGRADE-4.1.md](UPGRADE-4.1.md). Upgrading from 4.0? Read [UPGRADE-4.1.md](UPGRADE-4.1.md).

## Documentation

The 4.x documentation lives in this repository and is versioned with the code: [docs/4.x/README.md](docs/4.x/README.md) is the index (quickstart, configuration, background sync, referenced relationships, tenancy, console commands, upgrade guide, compatibility and known issues).

The external site https://docs.offlineagency.com/laravel-mongo-auto-sync/ documents **3.x only** (`jenssegers/mongodb`, Laravel 5.x - 8.x) and shows an outdated Composer name: do not use it for 4.x. The Composer package is `offline-agency/laravel-mongo-auto-sync`.

## Quickstart: embedded sync in 4.0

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

Sending `"tags": "[]"` removes the post from the tag; `$post->destroyWithSync()` deletes the post and removes its copy from the tag. With `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` the tag reaches the same state once a queue worker has run the `SyncTargetJob` (see [Background sync](#background-sync) and the table below).

### Synchronous vs background (queue) sync

| | Synchronous (default) | Background (`use_background_sync=true`) |
| --- | --- | --- |
| When targets are updated | inside `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` | when a worker runs the queued `SyncTargetJob`: targets are **eventually consistent** |
| What is copied | the request values (non-editable fields: the stored values) and `target_additional_data` | the mini model rebuilt from the **stored** source when the job runs, plus the `target_additional_data` of its request |
| Plain `save()` / `delete()` (no `*WithSync`) | targets are not touched | jobs are dispatched by the observer for relationships whose references or data changed |
| Jobs per operation | none | at most one per relationship (`withCoalescedTargetSync()`); none when nothing changed |
| Inside a transaction | target writes join the transaction | the job is queued at the commit, dropped on rollback (`ShouldQueueAfterCommit`) |
| `EmbedsOne` targets the source stops referencing, `destroyWithSync()` | the source stays in `EmbedsOne` targets (3.x behaviour); with `clean_embeds_one_targets=true` it is removed, as in the background | removed from `EmbedsMany` and `EmbedsOne` targets |
| Concurrent writes of the same source | the copy of the newest state wins: target writes are conditional on the source revision ([concurrency](docs/4.x/concurrency.md)) | same: reordered, retried or delayed jobs never overwrite a newer copy nor add back a removed one |
| Nested targets (level > 1) | not synchronised | not synchronised |
| Process crash after the source write | n/a (same request) | the owed job is lost: in-memory coalescing, no durable outbox ([design](docs/architecture/durable-sync-delivery.md)) |
| Repair | `mongo-sync:analyse`, `mongo-sync:sync-collection` | same |

Every limit is listed with its workaround in the [Known issues of the CHANGELOG](CHANGELOG.md#known-issues) and in [UPGRADE-4.0.md](UPGRADE-4.0.md#5-background-sync-opt-in).

## Configuration

Publish the configuration file using:
```bash
php artisan vendor:publish --provider="OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider" --tag="config"
```

Available options:

| Key | Env variable | Default | Description |
| --- | --- | --- | --- |
| `model_path` | | `app_path('Models')` | Path to your models (used by the console commands). |
| `model_namespace` | | `App\Models` | Namespace of your models. |
| `use_background_sync` | `MONGO_AUTO_SYNC_BACKGROUND_SYNC` | `false` | `false`: target collections are updated synchronously inside `storeWithSync()` / `updateWithSync()` / `destroyWithSync()`. `true`: the target updates are dispatched as a queued `SyncTargetJob` (eventual consistency): a queue worker must be running. |
| `clean_embeds_one_targets` | `MONGO_AUTO_SYNC_CLEAN_EMBEDS_ONE_TARGETS` | `false` | `true`: the synchronous path also removes the source from the `EmbedsOne` targets it stops referencing (`updateWithSync()`, moves, `null`) and when it is deleted (`destroyWithSync()`), as the background path always does. `false`: the `EmbedsOne` copy stays on those targets (3.x behaviour). |
| `queue_connection` | `MONGO_AUTO_SYNC_QUEUE_CONNECTION` | `null` | Queue connection used by `SyncTargetJob` (`null` = the application default). |
| `queue_name` | `MONGO_AUTO_SYNC_QUEUE_NAME` | `null` | Queue name used by `SyncTargetJob` (`null` = the connection default). |
| `logging` | `MONGO_AUTO_SYNC_LOGGING` | `false` | Log `storeWithSync` / `updateWithSync` calls at `debug` level. |
| `limits.*` | | `null` (unlimited) | Opt-in growth limits checked before the first write: `max_relationship_items`, `max_targets_per_write`, `max_embedded_copies`, `max_target_document_bytes`. See the [operations runbook](docs/4.x/operations.md#growth-limits). |

A full request must contain every relationship declared in `$mongoRelation` (send `null`, `""` or `"[]"` for an empty one), otherwise `InvalidRequestException` is thrown before anything is written: see [UPGRADE-4.0.md](UPGRADE-4.0.md#4-full-requests-must-contain-every-relationship-55). Partial requests are an option of the sync methods, not a config key: `$model->updateWithSync($request, $data, ['request_type' => 'partial'])`.

Applications whose forms post only the relationships they edit can set `missing_relationships` to `keep` (`MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS=keep`): a full request without a relationship key then keeps the stored relationship and refreshes its targets, as a partial request does. Plain fields are still required. The default, `throw`, is the behaviour described above.

### Background sync

With `use_background_sync=true`, saving or deleting a model dispatches a `SyncTargetJob` for each relationship with a target whose references or data changed. The job carries ids only (no request data). Since 4.1 its payload is limited to the source class and key, the relation keys it reads (`modelTarget`, `methodOnTarget`, `modelOnTarget`, `typeOnTarget`), the target ids to fill and to clean, the database context and, of the `target_additional_data`, only the values given for the items of the relation's mini model. It rebuilds the mini model from the stored source when it runs, and writes the targets with atomic MongoDB updates: running a job twice gives the same final state, and jobs of different sources on the same target do not overwrite each other. Jobs of **the same source** are not ordered, but their writes are: each copy is stamped with the revision of the source state the job read, and a target that holds a newer state keeps it, so a delayed, reordered or retried job never overwrites a newer copy nor adds back a removed one (see [concurrency](docs/4.x/concurrency.md)). Each job carries the `target_additional_data` of its own request, so an older override can win. A call that changes only `target_additional_data` (no field of the source, no reference) dispatches no job: the override reaches the targets with the next change of the source. A job dispatched inside a transaction (`DB::transaction()` or the `transaction` option) is queued when the transaction commits and dropped when it rolls back (`ShouldQueueAfterCommit`); laravel-mongodb does not report a `transaction()` whose callback failed, so a job registered in a failed transaction of your own runs at the next commit on the connection, where it only finds the stored state (see UPGRADE-4.0.md). Run a worker on the configured connection and queue, for example:

```bash
php artisan queue:work --queue=mongo_auto_sync
```

Nested targets (level > 1) are not synchronised, on either path.

Sources stored on another connection or in a tenant database are synced in their own database, on both paths: see [docs/tenancy.md](docs/tenancy.md).

One `storeWithSync()` / `updateWithSync()` saves the model once (since 4.1) and dispatches at most one job per relationship; an operation that changes nothing dispatches none. Group your own saves the same way with `withCoalescedTargetSync()`:

```php
$subItem->withCoalescedTargetSync(function (SubItem $subItem) {
    $subItem->navigation = $first;  $subItem->save();
    $subItem->navigation = $second; $subItem->save();
});   // one job: the final navigation, and both previous ones to clean
```

The grouping is kept in memory for the operation only: if the operation throws, the work already saved is still dispatched before the exception is rethrown, but a crash of the process loses it (durable delivery is a separate design, [docs/architecture/durable-sync-delivery.md](docs/architecture/durable-sync-delivery.md)).

### Target writes and model events

Since 4.1, on both paths a target is looked up through its model's query, global scopes included (tenant, soft deletes, collation, `$expr` with `let`), and every write filters by the stored `_id` of that target together with those scopes. A target outside the scope is never written; one that leaves it between the lookup and the write raises `ConstrainedWriteMissedException` (on the background path the job fails and the queue retries it). A global scope that turns the target query into an aggregation (`groupBy`) throws `InvalidConfigurationException` before anything is written. When a target exists both with a 24-hex string `_id` and with the `ObjectId` of the same digits, only the one stored with the type of the ref id is written. Targets are read and written in chunks of up to 250 ids (512 KiB of ids) per command; a target scope that shapes its result (sort, collation, `limit` / `skip` or other find options, `$expr` / `$where` / `$text` / geo filters, after-query callbacks on the underlying query builder), or a target collection with a default collation, is read one target at a time; Eloquent `afterQuery()` callbacks registered by a global scope are ignored, as Eloquent's own reads ignore them. On the synchronous path the targets are looked up after the source is saved. A target collection that uses Queryable Encryption is written with one `updateOne` per target, without update pipelines (not atomic against a concurrent sync of the same source): see [UPGRADE-4.1.md](UPGRADE-4.1.md#4-target-writes).

Since 4.1, `storeWithSync()` / `updateWithSync()` save the document once, so `saving` / `saved` / `creating` / `created` / `updating` / `updated` fire once per call. A `saving` / `creating` / `updating` listener that returns `false` cancels the whole operation: no target copy, no referenced child is written, and the instance gets back its state before the call. `destroyWithSync()` removes the referenced children and the target copies after the last `deleting` listener; a `deleting` listener that returns `false` cancels all of it. Details: [UPGRADE-4.1.md](UPGRADE-4.1.md#3-model-events-and-cancelled-operations).

### Disabling target sync for one operation

Write a source (and its own embedded / referenced relationships) without touching or scheduling the targets of that operation ([#45](https://github.com/offline-agency/laravel-mongo-auto-sync/issues/45), [#47](https://github.com/offline-agency/laravel-mongo-auto-sync/issues/47)):

```php
$article->storeWithSync($request, [], ['sync_targets' => false]);
$article->updateWithSync($request, [], ['sync_targets' => false]);
$article->destroyWithSync(false);           // the source is deleted, targets and referenced children are left as they are

$article->withoutTargetSync(function (Article $article) {
    $article->title = ['en' => 'Draft'];
    $article->save();                        // no target write, no SyncTargetJob for this instance
});
```

The switch applies to the model instance and the operation only: validation (#55), referenced-child ownership (#46) and every Eloquent / package event still run; other models saved inside the callback keep syncing; scopes nest and are restored after an exception. It does not cancel jobs queued by **earlier** operations: such a job rebuilds the mini model from the stored source when it runs, so it can still propagate values written with the switch off.

## Console Commands

### Check Model Configuration
Validate your model configurations and relationships:
```bash
php artisan mongo-sync:check-config
```

### Analyse Database
Check that every embedded reference with a target (`EmbedsOne` / `EmbedsMany`) points to an existing target document that embeds the source back:
```bash
php artisan mongo-sync:analyse [--fix]
```
- Models are discovered under `model_path` (sub-directories keep their sub-namespace) and in `other_models`; abstract and non-model classes are skipped, an absent optional `other_models` class is only noted.
- Exit code `0` only when the scan finds no anomaly and no error; `1` for a missing target, a missing back reference, an invalid configuration, an unreadable relation or a `HasOne`/`HasMany` relation with a target (not supported by the analyser).
- Without `--fix` nothing is written and no job is dispatched. With `--fix` at most one `SyncTargetJob` per source document and relation is dispatched (on `queue_connection` / `queue_name`) for missing back references; deleted targets are never recreated. The exit code stays `1`: run the command again after the worker to confirm.
- `--fix` treats the scanned document (the side holding the reference) as authoritative. A target whose `EmbedsOne` inverse already embeds another document is reported as a conflict and not repaired. The synchronous `updateWithSync()` does not clear `EmbedsOne` targets that a source stops referencing (3.x behaviour), so such stale copies appear as conflicts.
- Class names are compared case-insensitively; a model that cannot be loaded, a namespace that matches no class in `model_path` and a malformed `other_models` are configuration errors.
- Since 4.1 the sources are read with a cursor, in pages of up to 100 documents or 1000 references; the targets of a page are read with one query per chunk of up to 250 references (both stored forms of each id, at most ~512 kB of ids per query), and only their `_id` and back references are read. When the target model's query is not a plain filter (a global scope with `limit`, `skip`, sort, collation, projection, `let` or other find options, an `$expr` / `$where` / `$text` / geo filter, an aggregation or after-query callbacks), or when its Eloquent builder, its query builder or its `newCollection()` is customised, every reference is read on its own, as before, and the command prints `Per-reference reads for <target>: <reason>.`. A reference that matches an ObjectId/string twin pair is also read on its own. A collection or view created with a default collation (other than `simple`) is read one reference at a time too (`Per-reference reads for <target>: its collection has a default collation.`); the collation is read once per run with `listCollections`. With `--fix`, a target whose `EmbedsOne` inverse a repair of this run fills is claimed by that repair: a later source linking to it is reported as a conflict (`... which embeds <source> instead; not repaired.`), whatever the queue driver and whether the job already ran.
- The scan is not a consistent snapshot. By default it does not compare embedded values nor look for orphan copies on the target side: `--deep` adds the stale, duplicate and orphan checks; `--dry-run`, `--remove-orphans`, `--model`, `--ids`, `--limit` and `--format=json` and the exit codes `2` (invalid options) and `3` (incomplete scan) are described in the [operations runbook](docs/4.x/operations.md#analyse-and-repair).

### Sync Collection
Dispatch a `SyncTargetJob` for every document of a model:
```bash
php artisan mongo-sync:sync-collection "App\Models\Article"
```
Since 4.1 the argument must be an instantiable Eloquent model class: any other class (or an unknown one) is rejected with an error and exit code `1` before anything is read or dispatched. `--dry-run` counts the jobs and dispatches nothing.

### Benchmark
A CRUD diagnostic (not a comparative benchmark, see [BENCHMARK.md](BENCHMARK.md)): times insert, a batched read, update and delete of documents it creates and removes:
```bash
php artisan mongo-sync:benchmark "App\Models\Article" 100 [--payload=1024]
```
The read is one query per chunk of up to 250 documents: its average is per query. `--payload` adds a filler field of that many bytes to each document (by default the documents hold only what the model sets on `save()`).
It creates `count` documents with `save()`, reads, touches and deletes only those, and removes them at the end (also when an operation fails); existing documents are never read or changed. Since 4.1 the documents are identified by the exact `_id` of the run's successful insert commands (reads, the pinned update and delete of an `MDModel`, and the final cleanup use only that `_id`). On a `SoftDeletes` model the measured delete is the model's own (soft) delete, and the final cleanup physically removes the inserted documents, trashed ones included. The model must be stored in MongoDB and keyed by its document `_id` (`id` / `_id`); a model keyed by another field is refused with exit code 1. It runs only in the `local` and `testing` environments unless `--force` is passed.

### Drop Collection
Destroy every document of a model, one by one with `destroyWithSync()` (targets and referenced children are cleaned as usual):
```bash
php artisan drop:collection {collection_name} [--force]
```
The model is looked up by name in `model_path` (sub-directories included) and in `other_models`. Since 4.1 it runs only in the `local` and `testing` environments: anywhere else it exits with code `1` without touching the collection, unless `--force` is passed.


### Generate Model Documentation
Generate PHPDoc for your models:
```bash
php artisan model-doc:generate {collection_name}
```

## Exceptions

The package throws specific exceptions for better error handling:
- `InvalidConfigurationException`: Model or relationship configuration errors.
- `ModelNotFoundException`: Target model cannot be found.
- `InvalidRelationshipException`: Invalid relationship type.
- `InvalidRequestException`: Invalid request data.
- `ReferencedConflictException`: a concurrent change conflicts with a write; its subclass `ConstrainedWriteMissedException` is raised when a referenced child changed owner or (since 4.1) a target no longer matches its global scopes at write time.

## Troubleshooting

- **Sync not working?** Set `MONGO_AUTO_SYNC_LOGGING=true` and check the debug logs starting with `storeWithSync` or `updateWithSync`. With background sync enabled, make sure a queue worker is running.
- **Model not found?** Ensure your `model_path` and `model_namespace` in config are correct.
- **Invalid configuration?** Run `php artisan mongo-sync:check-config` to identify issues.

## Testing
Run the tests with:
``` bash
composer test
```

## Roadmap :rocket:
- Nested target synchronisation (level > 1).
- Better support for all field types.
- Add more tests.
- Nested relationships.
- Benchmark MongoDB vs Mysql (write and read operation).
- Fix typo errors.

## Contributing
Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security
If you discover any security-related issues, please email support@offlineagency.com instead of using the issue tracker.

## Credits
- [Giacomo Fabbian](https://github.com/Giacomo92)

- [All Contributors](https://github.com/offline-agency/laravel-mongo-auto-sync/graphs/contributors)

## About us
Offline Agency is a web design agency based in Padua, Italy. You'll find an overview of our projects [on our website](https://offlineagency.it/#home).

## License
The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
