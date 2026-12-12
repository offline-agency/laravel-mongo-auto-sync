# Performance tuning

Denormalization moves cost from reads to writes: reading a post with its tags is one document read, but every write of a post or a tag also writes the copies. This page explains where that cost comes from and how to keep it bounded. It contains no measurements: see [BENCHMARK.md](../../BENCHMARK.md) for the benchmark and its method.

## Cost model of one synchronous call

Sources: `src/Traits/RelationshipMongoTrait.php`, `src/Relationships/TargetWriter.php`, `src/Helpers/IdBatch.php`.

| Step | Round trips |
| --- | --- |
| Validation of the request | none for embedded relationships; reads of the named children for referenced ones |
| Save of the source (items and embedded copies together) | 1 |
| Per relationship with a target: upsert of the copy on the referenced targets | 1 lookup + 1 update per chunk of up to 250 ids (512 KiB of ids); the lookup is 1 read per id in the fallback below |
| Per relationship with a target: removal of the copy from targets no longer referenced (`EmbedsMany` inverses) | 1 lookup + 1 update per chunk, only when references were removed |
| Referenced children | each child is written through its own `storeWithSync()` / `updateWithSync()`, with its own events and syncs |
| `fresh()` returned by the call | 1 |

So a write costs roughly `2 + Σ over relationships with a target 2 × (ceil(referenced / 250) + ceil(removed / 250))` round trips, plus the referenced children and, once per process and target collection, a `listCollections` to read its default collation. The synchronous path rewrites the copy on **every** referenced target at **every** call, even when no copied field changed, and also for relationships the request omits (partial requests refresh their targets).

Background mode moves the target steps into a `SyncTargetJob` (1 read of the source, then the same lookup / removal / upsert), runs at most one job per relationship per call, and dispatches **no** job when neither the references nor the fields changed. Request latency then covers only the source save and the dispatch.

### Per-id fallback

Targets are read one id at a time (as in 4.0) when the target model's query shapes its result: a global scope with `limit`, `skip`, sort, collation, projection, `let` or other find options, a `$expr` / `$where` / `$text` / geo filter, after-query callbacks on the query builder, a custom Eloquent or query builder, a custom `newCollection()`, or a target collection with a default collation. Keep target scopes to plain filters, and grant `listCollections` to the application user, to keep batched reads. Target collections under Queryable Encryption cost three round trips per target.

## Fan-out

The fan-out of a write is the number of targets it reaches. With the running example:

- saving a post with 5 tags writes 5 tag documents;
- renaming a tag that 50 000 posts reference writes 50 000 post documents (200 chunks).

High fan-out relationships are the main cost. Options:

- use **background sync** for them, with workers sized for the queue ([queue-workers.md](queue-workers.md));
- copy only fields that **change rarely** (a slug or a name, not a view counter);
- use `['sync_targets' => false]` / `withoutTargetSync()` for bulk imports, then `mongo-sync:sync-collection` once;
- consider a referenced relationship (`HasMany`) or a plain query instead of a copy when the inverse list is large and rarely displayed whole.

## Target document size and the 16 MB limit

An `EmbedsMany` inverse grows by one copy per source: a tag referenced by many posts holds a copy of every post. MongoDB rejects documents above **16 MB** (BSON limit), and large documents make every read and every rewrite of the target slower long before that.

- **Mini models should copy only what the target displays**: `MiniPost` with `ref_id` and `title`, not the post's body. Every item of `modelOnTarget` is stored on every target.
- Estimate the worst case: `copies per target × size of one copy`. If it can grow without bound, do not embed that inverse: keep the copy on the many side only (`'has-target' => false` on that side) and query the other way.
- `is-ml` fields store every locale in every copy.

The package splits its own commands into chunks of 250 ids / 512 KiB so no command it builds exceeds the limit; it cannot shrink a document you made too large.

## Indexes

- Target writes filter by the target `_id` (always indexed), so they need no extra index.
- Your own reverse queries on copies, for example "posts with tag X", filter on `<relation>.ref_id`: index it.

  ```js
  db.posts.createIndex({ "tags.ref_id": 1 })
  ```

- Index the `foreignKey` of referenced children (`author_id`): every child read and write filters on it.
- Index the fields your global scopes filter on (tenant id, `deleted_at`), since target lookups run through them.

## Checklist

1. Mini models carry only displayed, rarely changing fields.
2. No unbounded `EmbedsMany` inverse.
3. Background sync for high fan-out relationships, with monitored workers.
4. Target global scopes are plain filters; `listCollections` granted.
5. Indexes on `<relation>.ref_id` for reverse queries and on referenced `foreignKey`s.
6. `'transaction' => true` only where atomicity is required ([transactions.md](transactions.md)).
