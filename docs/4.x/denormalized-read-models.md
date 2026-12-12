# Automatic denormalized read-model synchronization for MongoDB

A read model is a document shaped for the page that reads it: a product page wants the product with its category name, an order history wants each line with the product name and price. In MongoDB the usual way to build one is to embed copies of the related documents. The question this page answers is **which copies must follow the original, and which must not**.

Requirements: the package installed ([installation.md](installation.md)); models extending `MDModel`. The example runs in the default synchronous mode; the same declarations work with [queued propagation](queued-denormalized-sync.md).

## Three ways to point at another document

| Design | Stored in the reader | When the original changes | Use it for |
| --- | --- | --- | --- |
| **Reference** | only the id (`category_id`) | nothing to update; every read needs a second query or a `$lookup` | data that changes often, large or unbounded relationships, pages that rarely need the related fields |
| **Mutable projection** | a copy of selected fields, kept in sync (`category: {ref_id, name}`) | the package rewrites the copy (`storeWithSync()` / `updateWithSync()` / `destroyWithSync()`, or a queued job) | fields shown on every read that change rarely: names, slugs, labels, avatars |
| **Immutable snapshot** | a copy of selected fields that must never change (`lines: [{ref_id, name, price}]`) | nothing, on purpose | facts at a point in time: an order line, an invoice, an audit entry |

The package automates the second row. The third row uses the same embedded models but declares **no target**, so nothing ever rewrites it: an order line must not change when the product is renamed or repriced.

## Example: product, category and order

<!-- example:product-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Category extends MDModel
{
    protected $items = [
        'name' => [],
        'slug' => [],
    ];

    protected $mongoRelation = [
        'products' => [
            'type' => 'EmbedsMany',
            'model' => MiniProduct::class,
            'modelTarget' => Product::class,
            'methodOnTarget' => 'category',
            'modelOnTarget' => MiniCategory::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function products()
    {
        return $this->embedsMany(MiniProduct::class);
    }
}
```

<!-- example:product-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Product extends MDModel
{
    protected $items = [
        'name' => [],
        'price' => [],
    ];

    protected $mongoRelation = [
        // mutable projection: follows the category
        'category' => [
            'type' => 'EmbedsOne',
            'model' => MiniCategory::class,
            'modelTarget' => Category::class,
            'methodOnTarget' => 'products',
            'modelOnTarget' => MiniProduct::class,
        ],
    ];

    public function category()
    {
        return $this->embedsOne(MiniCategory::class);
    }
}
```

<!-- example:product-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Order extends MDModel
{
    protected $items = [
        'number' => [],
    ];

    protected $mongoRelation = [
        // immutable snapshot: no target, nothing rewrites it
        'lines' => [
            'type' => 'EmbedsMany',
            'model' => OrderLine::class,
            'has-target' => false,
        ],
    ];

    public function lines()
    {
        return $this->embedsMany(OrderLine::class);
    }
}
```

The mini models choose the copied fields. `OrderLine` adds `quantity`, which only the order knows.

<!-- example:product-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniCategory extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => []];
}
```

<!-- example:product-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniProduct extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => [], 'price' => []];
}
```

<!-- example:product-categories:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class OrderLine extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => [], 'price' => [], 'quantity' => []];
}
```

Create a category, a product in it, and an order that snapshots the product:

<!-- example:product-categories:run -->
```php
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Request;

$category = (new Category)->storeWithSync(new Request(['name' => 'Tents', 'slug' => 'tents', 'products' => null]));

$product = (new Product)->storeWithSync(new Request([
    'name' => 'Two-person tent',
    'price' => 24900,
    'category' => json_encode([['ref_id' => $category->id, 'name' => 'Tents']]),
]));

$order = (new Order)->storeWithSync(new Request([
    'number' => 'SO-1001',
    'lines' => json_encode([['ref_id' => $product->id, 'name' => 'Two-person tent', 'price' => 24900, 'quantity' => 2]]),
]));
```

Rename the category and reprice the product, each through its sync method:

<!-- example:product-categories:run -->
```php
Category::findOrFail($category->id)->updateWithSync(new Request(['name' => 'Tents & shelters']), [], ['request_type' => 'partial']);

Product::findOrFail($product->id)->updateWithSync(new Request(['name' => 'Trail tent 2P', 'price' => 22900]), [], ['request_type' => 'partial']);
```

Stored documents are shown without `created_at` / `updated_at` and, from the Unreleased version on, without the sync bookkeeping fields `_sync_revision`, `_sync_epoch` and `_sync_refs` ([concurrency](concurrency.md)).

The product's category projection followed the rename:

<!-- example:product-categories:stored products -->
```json
{
    "_id": "PRODUCT_ID",
    "name": "Trail tent 2P",
    "price": 22900,
    "category": {"ref_id": "CATEGORY_ID", "name": "Tents & shelters"}
}
```

The category's list of products followed the new name and price:

<!-- example:product-categories:stored categories -->
```json
{
    "_id": "CATEGORY_ID",
    "name": "Tents & shelters",
    "slug": "tents",
    "products": [
        {"ref_id": "PRODUCT_ID", "name": "Trail tent 2P", "price": 22900}
    ]
}
```

The order line is a snapshot: it still says what was sold, at the price it was sold.

<!-- example:product-categories:stored orders -->
```json
{
    "_id": "ORDER_ID",
    "number": "SO-1001",
    "lines": [
        {"ref_id": "PRODUCT_ID", "name": "Two-person tent", "price": 24900, "quantity": 2}
    ]
}
```

## Article and category

A blog uses the same shape: an article embeds its category (`EmbedsOne`), a category embeds the titles of its articles (`EmbedsMany`, for the category page). The declarations mirror `Product` and `Category` above:

```php
class Article extends MDModel
{
    protected $items = ['title' => [], 'body' => []];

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

Keep the article's **body** out of `MiniArticle`: copy the fields the category page shows (title, slug, date), not the content. A copy of a large field multiplies the cost of every update and grows the category document.

## Choosing what to copy

- Copy fields that are read with the reader on most requests and change rarely.
- Keep `EmbedsMany` inverses bounded: a category with a million products cannot embed them all (a MongoDB document is limited to 16 MB, and every product rename rewrites the category). For unbounded sides keep a reference and query, or embed only on the bounded side by declaring `'has-target' => false`.
- A copy that must record history is a snapshot: declare it without target, and never route it through a relationship that has one.
- Measure on your data before you decide. The [benchmark](../../BENCHMARK.md) compares MySQL, referenced MongoDB documents, this package (synchronous and queued) and hand-written denormalization on the same blog, and documents how to reproduce the run.

## Limitations

- Copies of copies (level 2) are not synchronised: a product's category projection does not carry the category's parent.
- The source stores the copy that the request sends: build relationship payloads from the stored documents ([security.md](security.md#what-the-package-does-not-guarantee)).
- Writes made outside the sync methods (raw queries, plain `save()` in synchronous mode) leave projections stale until repaired with `mongo-sync:sync-collection` ([console-commands.md](console-commands.md)).

Related: [embedded relationships](embedded-relationships.md), [performance](performance.md), [alternatives](alternatives.md), [FAQ](faq.md).
