# Alternatives to automatic denormalized copy synchronization

This package solves one problem: keeping **embedded copies** of MongoDB documents in sync inside a Laravel application, on the write path, for relationships you declare. Several other designs answer the same need (fast reads of related data) or a neighbouring one. This page compares them honestly, including the cases where another approach is the better choice.

## Comparison

| Approach | Scope | Consistency of the copies | Effort | Main limitations | Better choice when |
| --- | --- | --- | --- | --- | --- |
| **Native laravel-mongodb + hand-written observers or services (DIY)** | Whatever you write | Whatever you implement: usually synchronous in the request | High: one `$push` / `$pull` / `$set` per relationship, per operation, plus deletes, moves and retries; tests for each | Easy to miss a path (moved references, deletes, bulk imports); duplicated logic across controllers and jobs | You have one or two copies, unusual rules (conditional copies, computed fields), or cannot add a dependency |
| **This package** | Inverse `EmbedsOne` / `EmbedsMany` copies declared in `$mongoRelation`, plus referenced `HasOne` / `HasMany` children | Synchronous in the `*WithSync()` call, or eventual through a queued job; one level of targets | Low: declarations and mini models; writes go through `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` | Plain `save()` syncs only in background mode; nested targets (level 2) not synchronised; no ordering between concurrent jobs of one source; no durable outbox ([known-limitations.md](known-limitations.md)) | Read-heavy pages over a stable set of relationships, written by a Laravel application |
| **References with `$lookup` or a second query** | Any relationship | Always current: nothing is copied | Low on writes; every read pays a join or an extra query | Read cost grows with the number of relationships; `$lookup` on large collections needs careful indexes | Data that changes often, unbounded relationships, or reads that rarely need the related fields |
| **MongoDB change streams** | Every write to a collection, from any client (other services, shell, imports) | Eventual; needs a long-running consumer with resume tokens; replica set or sharded cluster required | Medium to high: consumer process, resume and replay handling, projection code | You write the projection logic yourself; operational component to run and monitor | Writers outside your Laravel application must also update the copies |
| **Event sourcing / projections** | Domain events rebuilt into read models | Eventual, replayable from the event log | High: event store, projectors, replays, versioning | A different architecture, not a library you add to existing models | You need an audit history, temporal queries or many differently shaped read models |
| **SQL projections or replication** | Relational sources copied into MongoDB (or the opposite) | Depends on the tool (CDC pipelines, ETL jobs) | Medium to high: an external pipeline | Not an ORM feature; mapping and schema drift are yours | Your source of truth is a relational database, or you integrate with reporting systems |

None of these is a backup. Copies kept in sync propagate a wrong write as faithfully as a correct one: back up with `mongodump` or your provider's snapshots ([security.md](security.md#console-commands)).

## When the package is the wrong tool

- Your writes do not go through Laravel (several services write the same collections): a change-stream consumer sees every writer; this package sees only its own sync methods (and, in background mode, Eloquent saves).
- The related data changes on almost every request and is read rarely: references cost less.
- A copy must be computed from several documents (totals, counters, aggregates): write it explicitly, or use projections.
- You need copies of copies to follow (level 2): 4.1 does not synchronise nested targets.

## Example: the reference design in plain laravel-mongodb

For comparison, the reference design needs no package at all. A book stores the id of its publisher, and the read joins them with `$lookup`. Renaming the publisher needs nothing else: the next read sees the new name. The cost moves to every read.

<!-- example:reference-lookup:model -->
```php
<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Publisher extends Model
{
    protected $guarded = [];
}
```

<!-- example:reference-lookup:model -->
```php
<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Book extends Model
{
    protected $guarded = [];
}
```

<!-- example:reference-lookup:run -->
```php
use App\Models\Book;
use App\Models\Publisher;
use MongoDB\BSON\ObjectId;

$publisher = Publisher::create(['name' => 'Northwind Press']);
$book = Book::create(['title' => 'Field notes', 'publisher_id' => new ObjectId($publisher->id)]);

$publisher->update(['name' => 'Northwind Books']);   // nothing to propagate

$rows = Book::raw(fn ($collection) => $collection->aggregate([
    ['$lookup' => ['from' => 'publishers', 'localField' => 'publisher_id', 'foreignField' => '_id', 'as' => 'publisher']],
    ['$project' => ['_id' => 0, 'title' => 1, 'publisher.name' => 1]],
], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]))->all();
```

<!-- example:reference-lookup:value $rows -->
```json
[
    {"title": "Field notes", "publisher": [{"name": "Northwind Books"}]}
]
```

With this package the book would instead embed `{"ref_id": ..., "name": "Northwind Press"}` and the rename would rewrite it (see [denormalized-read-models.md](denormalized-read-models.md)): one more write when the publisher changes, no join on any read.

## Choosing

1. List the pages that must be fast and the related fields they show.
2. For each relationship, estimate how often the copied fields change and how many documents hold a copy (fan-out).
3. Rarely changing fields with bounded fan-out: embedded copies (this package, synchronous; queued when the fan-out is large).
4. Frequently changing or unbounded: references.
5. Writers outside Laravel: change streams. History or many read models: event sourcing.

Measure on your data: [BENCHMARK.md](../../BENCHMARK.md) describes a reproducible comparison of MySQL, referenced MongoDB documents, this package and hand-written denormalization.

Related: [denormalized read models](denormalized-read-models.md), [performance](performance.md), [FAQ](faq.md).
