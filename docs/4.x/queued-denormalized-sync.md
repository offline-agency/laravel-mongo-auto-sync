# Queue-backed denormalized document synchronization with Laravel MongoDB

Denormalized documents carry copies of other documents: a catalog item stores the name of its brand so that a product list is one query. When the brand is renamed, every catalog item must be rewritten, and for a popular brand that can be thousands of documents. Doing it inside the HTTP request makes the request as slow as the fan-out. **Queued propagation** moves those writes to a Laravel queue worker: the request writes the brand and returns; a `SyncTargetJob` updates the copies shortly after.

This page sets up background sync end to end, with an example that the test suite runs on a real MongoDB and a real queue.

## Requirements

- The package installed ([installation.md](installation.md)) and models extending `MDModel`.
- A Laravel queue connection (database, Redis, SQS, Beanstalkd, or laravel-mongodb's `mongodb` driver) and a running worker. Without a worker, the copies are never updated.
- The same configuration (connections, `context_resolver`) on the web servers and on the workers.

## 1. Configure the queue

```dotenv
QUEUE_CONNECTION=redis
```

<!-- example:catalog-brands:env -->
```dotenv
MONGO_AUTO_SYNC_BACKGROUND_SYNC=true
MONGO_AUTO_SYNC_QUEUE_CONNECTION=redis
MONGO_AUTO_SYNC_QUEUE_NAME=catalog_sync
```

`MONGO_AUTO_SYNC_QUEUE_CONNECTION` and `MONGO_AUTO_SYNC_QUEUE_NAME` are optional (`null`: the application's default connection and its default queue). A dedicated queue keeps sync jobs from waiting behind slow application jobs and lets you size its workers separately. All keys: [configuration.md](configuration.md).

## 2. Declare the copies

A catalog item embeds a summary of its brand (`EmbedsOne`); a brand embeds a summary of each of its items (`EmbedsMany`). Both sides are declared once; the mini models list the copied fields.

<!-- example:catalog-brands:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Brand extends MDModel
{
    protected $items = [
        'name' => [],
        'country' => [],
    ];

    protected $mongoRelation = [
        'catalog_items' => [
            'type' => 'EmbedsMany',
            'model' => MiniCatalogItem::class,
            'modelTarget' => CatalogItem::class,
            'methodOnTarget' => 'brand',
            'modelOnTarget' => MiniBrand::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function catalog_items()
    {
        return $this->embedsMany(MiniCatalogItem::class);
    }
}
```

<!-- example:catalog-brands:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class CatalogItem extends MDModel
{
    protected $items = [
        'sku' => [],
        'title' => [],
    ];

    protected $mongoRelation = [
        'brand' => [
            'type' => 'EmbedsOne',
            'model' => MiniBrand::class,
            'modelTarget' => Brand::class,
            'methodOnTarget' => 'catalog_items',
            'modelOnTarget' => MiniCatalogItem::class,
        ],
    ];

    public function brand()
    {
        return $this->embedsOne(MiniBrand::class);
    }
}
```

<!-- example:catalog-brands:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniBrand extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
```

<!-- example:catalog-brands:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniCatalogItem extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'sku' => [],
        'title' => [],
    ];
}
```

## 3. Write, then let the worker propagate

<!-- example:catalog-brands:run -->
```php
use App\Models\Brand;
use App\Models\CatalogItem;
use Illuminate\Http\Request;

$brand = (new Brand)->storeWithSync(new Request([
    'name' => 'Northwind',
    'country' => 'NO',
    'catalog_items' => null,
]));

$catalogItem = (new CatalogItem)->storeWithSync(new Request([
    'sku' => 'NW-TENT-2',
    'title' => 'Two-person tent',
    'brand' => json_encode([['ref_id' => $brand->id, 'name' => 'Northwind']]),
]));
```

Stored documents are shown without `created_at` / `updated_at` and, from the Unreleased version on, without the sync bookkeeping fields `_sync_revision`, `_sync_epoch` and `_sync_refs` ([concurrency](concurrency.md)).

The catalog item is stored at once, with the brand copy the request sent. The brand's own list of items is a copy owned by the queue: until a worker runs, it is still empty.

<!-- example:catalog-brands:stored brands -->
```json
{
    "_id": "BRAND_ID",
    "name": "Northwind",
    "country": "NO",
    "catalog_items": []
}
```

Run a worker on the same connection and queue (in production, keep it alive with Supervisor, systemd or Horizon):

<!-- example:catalog-brands:worker -->
```bash
php artisan queue:work redis --queue=catalog_sync
```

<!-- example:catalog-brands:stored brands -->
```json
{
    "_id": "BRAND_ID",
    "name": "Northwind",
    "country": "NO",
    "catalog_items": [
        {"ref_id": "CATALOG_ITEM_ID", "sku": "NW-TENT-2", "title": "Two-person tent"}
    ]
}
```

Renaming the brand queues one job for its `catalog_items` relationship. Until the worker runs it, the catalog items keep the old name: the copies are **eventually consistent**.

<!-- example:catalog-brands:run -->
```php
Brand::findOrFail($brand->id)->updateWithSync(new Request(['name' => 'Northwind Outdoor']), [], ['request_type' => 'partial']);
```

<!-- example:catalog-brands:stored catalog_items -->
```json
{
    "_id": "CATALOG_ITEM_ID",
    "sku": "NW-TENT-2",
    "title": "Two-person tent",
    "brand": {"ref_id": "BRAND_ID", "name": "Northwind"}
}
```

<!-- example:catalog-brands:worker -->
```bash
php artisan queue:work redis --queue=catalog_sync
```

<!-- example:catalog-brands:stored catalog_items -->
```json
{
    "_id": "CATALOG_ITEM_ID",
    "sku": "NW-TENT-2",
    "title": "Two-person tent",
    "brand": {"ref_id": "BRAND_ID", "name": "Northwind Outdoor"}
}
```

In background mode a plain Eloquent `save()` propagates too: the package's observer sees that a copied field changed and queues the same job. This is the only mode in which plain `save()` / `delete()` reach the copies.

<!-- example:catalog-brands:run -->
```php
$brand = Brand::findOrFail($brand->id);
$brand->name = 'Northwind Gear';
$brand->save();
```

<!-- example:catalog-brands:worker -->
```bash
php artisan queue:work redis --queue=catalog_sync
```

<!-- example:catalog-brands:stored catalog_items -->
```json
{
    "_id": "CATALOG_ITEM_ID",
    "sku": "NW-TENT-2",
    "title": "Two-person tent",
    "brand": {"ref_id": "BRAND_ID", "name": "Northwind Gear"}
}
```

## What the job guarantees

- **Ids only in the payload.** The job carries the source and target ids and the relation keys, not the request. When it runs it reloads the source and rebuilds the copy from the **stored** document ([consistency.md](consistency.md)).
- **Idempotent.** Running a job twice gives the same documents, so retries and `php artisan queue:retry` are safe.
- **No resurrection.** A stale job never re-adds a reference that the source no longer holds: removals are computed from the stored source.
- **One job per relationship and operation.** `storeWithSync()` / `updateWithSync()` coalesce their saves; `withCoalescedTargetSync()` does the same for your own saves ([sync-modes.md](sync-modes.md#background-mode-in-detail)).
- **After commit.** Inside a transaction the job is queued when it commits and dropped on rollback ([transactions.md](transactions.md)).

## Retries and failures

`SyncTargetJob` sets no `$tries` or `$backoff`: the worker options apply (`--tries=3 --backoff=10`). Failed jobs land in `failed_jobs`; fix the cause and run `php artisan queue:retry all`. The exceptions a job can fail with, and what a retry does, are listed in [queue-workers.md](queue-workers.md#retries-and-failed-jobs).

## Limits you must plan for

| Limit | Consequence | What to do |
| --- | --- | --- |
| Eventual consistency | Between the write and the job, readers see the old copy. | Use synchronous mode for relationships that must be current right after the write. |
| No ordering between jobs of the same source | Two quick renames handled by two workers can finish in either order; the job that runs last writes the copy it rebuilt from the stored source at that moment. | Usually self-correcting; run `mongo-sync:analyse` periodically ([consistency.md](consistency.md)). |
| No durable outbox | If the process dies after the source write and before the job is queued, the job is lost and the copies stay stale until the next write of the source. A durable delivery design is **proposed, not released** ([design](../architecture/durable-sync-delivery.md), see its pull request). | After incidents run `mongo-sync:analyse` and repair with `--fix` or `mongo-sync:sync-collection` ([console-commands.md](console-commands.md)). |
| Writes outside Eloquent | Raw queries and other services do not trigger the observer. | Re-sync with `mongo-sync:sync-collection`. |
| Nested targets | Copies of copies (level 2) are not synchronised. | Re-save the intermediate document. |
| `EmbedsOne` deletes | Background mode clears `EmbedsOne` inverses on delete; synchronous mode does not ([details](embedsone-embedsmany-propagation.md#known-limitation-embedsone-inverses-on-the-synchronous-path)). | Prefer background mode for those relationships. |

Deploys: run `php artisan queue:restart` after each deploy so that workers load the new code, and drain the queue before upgrading the package ([queue-workers.md](queue-workers.md)).

Related: [synchronous vs background sync](sync-modes.md), [inverse embedded relationship synchronization](inverse-embedded-relationship-sync.md), [FAQ](faq.md).
