# Frequently asked questions

Short answers, each with a link to the page that explains it in full. They describe 4.1.

## How do I keep MongoDB embedded copies synchronized across collections in Laravel?

Declare the relationship and its inverse once in `$mongoRelation` on both models, define the copied fields in small "mini" models, and write through `storeWithSync()`, `updateWithSync()` and `destroyWithSync()`. The package then adds, rewrites or removes the copy on every related document, in the same call (default) or through a queued job. This is denormalized document synchronization on top of `mongodb/laravel-mongodb`: it does not replace the ODM. Start with the [README quickstart](../../README.md#five-minute-quickstart) and [getting-started.md](getting-started.md).

## How do I maintain inverse EmbedsOne and EmbedsMany copies on create, update and delete?

An `EmbedsMany` inverse is a list (a category lists its articles); an `EmbedsOne` inverse is a single field (an article holds its category). Create appends or sets the copy, an update rewrites it, a move pulls it from the old target, and a delete pulls it. One exception: in the default synchronous mode a deleted or unlinked source is **not** cleared from `EmbedsOne` inverses; background mode clears it. Full table and a tested example: [embedsone-embedsmany-propagation.md](embedsone-embedsmany-propagation.md).

## Can I avoid hand-writing Eloquent observers to keep the copies in sync?

Yes. The relationship declaration replaces the `$push` / `$pull` / `$set` code you would otherwise write for each relationship, operation and edge case (moved references, deletes, retries). The package ships its own Eloquent observer, but it only acts in background mode; in synchronous mode the sync methods do the work. Example with clients and contracts: [inverse-embedded-relationship-sync.md](inverse-embedded-relationship-sync.md). When a hand-written observer is still the better choice: [alternatives.md](alternatives.md).

## Does a plain save() update the copies?

Not in the default synchronous mode: `save()`, `update()` and `delete()` change the document only. Use the `*WithSync()` methods, or enable background mode, where the observer queues a job for plain Eloquent saves and deletes as well. Raw queries are never seen.

<!-- example:article-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Category extends MDModel
{
    protected $items = ['name' => []];

    protected $mongoRelation = [
        'articles' => [
            'type' => 'EmbedsMany',
            'model' => MiniArticle::class,
            'modelTarget' => Article::class,
            'methodOnTarget' => 'category',
            'modelOnTarget' => MiniCategory::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function articles()
    {
        return $this->embedsMany(MiniArticle::class);
    }
}
```

<!-- example:article-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Article extends MDModel
{
    protected $items = ['title' => []];

    protected $mongoRelation = [
        'category' => [
            'type' => 'EmbedsOne',
            'model' => MiniCategory::class,
            'modelTarget' => Category::class,
            'methodOnTarget' => 'articles',
            'modelOnTarget' => MiniArticle::class,
        ],
    ];

    public function category()
    {
        return $this->embedsOne(MiniCategory::class);
    }
}
```

<!-- example:article-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniCategory extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => []];
}
```

<!-- example:article-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniArticle extends DefaultMini
{
    protected $items = ['ref_id' => [], 'title' => []];
}
```

<!-- example:article-categories:run -->
```php
use App\Models\Article;
use App\Models\Category;
use Illuminate\Http\Request;

$category = (new Category)->storeWithSync(new Request(['name' => 'Databases', 'articles' => null]));
$article = (new Article)->storeWithSync(new Request([
    'title' => 'Embedding or referencing?',
    'category' => json_encode([['ref_id' => $category->id, 'name' => 'Databases']]),
]));

$category = Category::findOrFail($category->id);
$category->name = 'Data';
$category->save();
```

Stored documents are shown without `created_at` / `updated_at` and, from the Unreleased version on, without the sync bookkeeping fields `_sync_revision`, `_sync_epoch` and `_sync_refs` ([concurrency](concurrency.md)).

The plain `save()` renamed the category only; the article keeps the old copy:

<!-- example:article-categories:stored articles -->
```json
{
    "_id": "ARTICLE_ID",
    "title": "Embedding or referencing?",
    "category": {"ref_id": "CATEGORY_ID", "name": "Databases"}
}
```

`updateWithSync()` rewrites it:

<!-- example:article-categories:run -->
```php
$category->updateWithSync(new Request(['name' => 'Data stores']), [], ['request_type' => 'partial']);
```

<!-- example:article-categories:stored articles -->
```json
{
    "_id": "ARTICLE_ID",
    "title": "Embedding or referencing?",
    "category": {"ref_id": "CATEGORY_ID", "name": "Data stores"}
}
```

Details: [inverse-embedded-relationship-sync.md](inverse-embedded-relationship-sync.md#a-plain-save-does-not-sync-in-the-default-mode).

## How do I model articles and categories, or products and categories? What about snapshots?

Embed a summary of the category in each article or product (`EmbedsOne`) and, if the category page needs it, a list of article titles or product names in the category (`EmbedsMany`). Copy only the fields the pages show. For facts that must not change later, such as an order line with the name and price at the time of sale, declare the embedded relationship **without** a target (`'has-target' => false`): nothing rewrites it. Tested examples of all three: [denormalized-read-models.md](denormalized-read-models.md).

## With queue workers: what about lag, retries, stale writes, crashes and repair?

- **Lag**: in background mode the copies are eventually consistent: they change when a worker runs the `SyncTargetJob`.
- **Retries**: the job carries ids only and rebuilds the copy from the stored source, so retrying is safe; use `--tries` and `queue:retry`.
- **Stale writes**: a stale job never re-adds a reference the source no longer holds. Two jobs of the same source are not ordered, so the copy rebuilt by the job that runs last wins.
- **Crashes**: there is no durable outbox; a job lost between the source write and the dispatch leaves the copies stale until the next write of the source.
- **Repair**: `php artisan mongo-sync:analyse` finds missing back references, `--fix` queues repairs, `mongo-sync:sync-collection` rewrites every copy of a model.

Setup and a tested example (Brand copies inside CatalogItem documents): [queued-denormalized-sync.md](queued-denormalized-sync.md). Workers and failures: [queue-workers.md](queue-workers.md); guarantees: [consistency.md](consistency.md).

## Does it work with multi-tenancy, global scopes, replica-set transactions, deletion and large fan-out?

- **Tenancy**: sources on other connections are synced on their connection; for tenant databases chosen at runtime configure a `context_resolver`, which queued jobs use to run in the right tenant ([multi-tenancy.md](multi-tenancy.md)).
- **Global scopes**: targets are read and written through their model's query, scopes included; a target outside the scope is skipped. A scope that reads request or auth state is empty in a queue worker: see [security.md](security.md#what-the-package-does-not-guarantee).
- **Transactions**: `['transaction' => true]` writes the source, its referenced children and the synchronous target writes in one MongoDB transaction on a replica set or sharded cluster; jobs are queued after commit ([transactions.md](transactions.md)).
- **Deletion**: `destroyWithSync()` removes the copies (with the `EmbedsOne` exception above); `destroyWithSync(false)` deletes the document only ([embedsone-embedsmany-propagation.md](embedsone-embedsmany-propagation.md)).
- **Large fan-out**: target writes are chunked, but every copy is still written; use background mode for wide relationships and keep `EmbedsMany` lists bounded (16 MB document limit) ([performance.md](performance.md)).

## How is this different from an ODM, change data capture, backups or SQL replication?

- **ODM** (`mongodb/laravel-mongodb`): maps documents to Eloquent models and supports embedded relationships, but does not keep separate copies in other documents in sync. This package extends it for that one job.
- **Change data capture / change streams**: sees every writer, including other services, but you run a consumer and write the projection logic yourself.
- **Backups**: a synchronized copy is not a backup; it propagates mistakes too.
- **SQL replication or projections**: move data between systems; they are not part of your Laravel models.

Comparison table and when each is the better choice: [alternatives.md](alternatives.md).

## Is there a fair MySQL vs MongoDB benchmark, and how can I reproduce it?

The comparison runs in the demo application [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog) with `php artisan blog:benchmark`: MySQL with Eloquent, MongoDB with references, this package in both sync modes, and hand-written denormalization, on the same data and scenarios. [BENCHMARK.md](../../BENCHMARK.md) lists the fairness rules, how to reproduce the run, and why `mongo-sync:benchmark` is a diagnostic rather than a comparison. Results are published only from committed result files.
