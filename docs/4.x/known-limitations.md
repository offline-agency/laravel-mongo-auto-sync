# Known limitations

The known issues of 4.x, grouped by area. The authoritative lists are the "Known issues" sections of the CHANGELOG, for [4.2.0](../../CHANGELOG.md#known-issues), [4.1.0](../../CHANGELOG.md#known-issues-1) and [4.0.0](../../CHANGELOG.md#known-issues-2); an issue fixed in a later version is not repeated here.

## Sync scope

- **One level only**: nested targets (level > 1) are not synchronised, on either path ([design, not implemented](../architecture/recursive-target-sync.md)).
- **Synchronous `EmbedsOne` inverses**: the synchronous `updateWithSync()` does not clear an `EmbedsOne` target the source stops referencing, and the synchronous `destroyWithSync()` removes the source from `EmbedsMany` inverses only (3.x behaviour). The background path cleans both.
- **External writes** (raw queries, other services) are not propagated ([design, not implemented](../architecture/change-stream-adapter.md)).
- A target that leaves its model's global scopes is never written: its existing copy stays and may be stale.

## Concurrency and delivery

- Two syncs of the **same source** running concurrently are not ordered: the older copy can win on a target ([roadmap B](../compatibility/roadmap.md#b-concurrency-p1), [stale-write protection design](../architecture/stale-write-protection.md)).
- Queued `target_additional_data`: each job carries its own call's override, so an older one can win; a call that changes only the override dispatches no job.
- A stale `EmbedsOne` update or delete is last-writer-wins, as in laravel-mongodb.
- Coalesced jobs live in memory: a crash after the source write loses them (no durable outbox, [design](../architecture/durable-sync-delivery.md)).
- laravel-mongodb does not report a failed `transaction()` callback to Laravel: in a transaction of your own, a job registered in it runs at the next commit (it only finds the stored state).
- Synchronous target sync evaluates a source-dependent target scope against the saved source; without `'transaction' => true` a concurrent change between the save and the target write can change which targets are eligible.

## Atomicity

- Without `'transaction' => true`, a failure after the source write leaves the source and the targets written so far; `ConstrainedWriteMissedException` on a target leaves the source and the other targets written.
- Chunked target reads and writes (250 ids / 512 KiB per command) are atomic across chunks only with `'transaction' => true`.
- Queryable Encryption target collections: an `EmbedsMany` copy is replaced by several single-document updates (not atomic; not tested against a real deployment). With `w=0` and a scope that reads the synced list, the copy is not written and nothing is reported.
- An embedded mini model with relationships of its own is saved as its own document while it is built: a cancelled top-level save without `'transaction' => true` leaves it written.
- After a failed call outside a transaction the instance keeps the attributes the call set: reload it.

## Referenced relationships

- Relations with `limit` / `skip`: the window check before each child write is a separate read; without `'transaction' => true` a concurrent change can move a child out of the window in between.
- A child deleted through its parent loses its own referenced children and target copies before its constrained delete: a child re-parented in that window keeps its document but loses them.
- Constrained child writes need an acknowledged write concern: under `w=0` they throw `ConstrainedWriteMissedException`; a collated relation cannot be written with `w=0`.
- A builder delete with filter options and a limit greater than 1 deletes every match, as laravel-mongodb does.

## Ids and collations

- Twins (an `ObjectId` and its hexadecimal string) are supported by target sync only: source twins are not distinguished, and a plain `save()` of a document stored with a 24-hex string `_id` is cast by laravel-mongodb. Embedded items whose ids are the integer and the string of the same digits are not supported in `dissociate()`, nor embedded writes on a parent whose `_id` is a hexadecimal string.
- Under a collation, only the package's `_id` and `ref_id` comparisons are exact; other conditions use the collation.
- Batched target reads read each target collection's default collation once per process (`listCollections` privilege needed, otherwise one read per id). Long-running workers keep it: after recreating a collection with another collation, run `queue:restart` or `IdBatch::flushCollations()`.
- Unacknowledged writes (`w=0`): no counts, so a target that left its scope is not detected; a collation cannot be used.
- Id lists that your own relations or scopes add to a query are not chunked by the package.

## Performance-related

- Target scopes that shape their result, custom builders or `newCollection()`, and collated collections fall back to one read per target ([performance.md](performance.md#per-id-fallback)).
- `mongo-sync:analyse` reads per reference when the target query has any `afterQuery()` callback; it is not a consistent snapshot; `EmbedsOne` repair claims live in memory for one run, so two concurrent `--fix` runs can both repair the same target.

## Other

- `getRandom()` / `getRandomRow()`: outside a transaction, a document deleted between the two reads is missing and the "fewer than requested" exception reports the lower count; queries an aggregation cannot reproduce are sampled by reading every scoped result.
- `mongo-sync:benchmark` on a plain laravel-mongodb model whose `_id` is a 24-hex string updates and deletes through the model's key query, which laravel-mongodb casts to an `ObjectId`.
- PHP 8.6 with Laravel 12 works, with deprecations emitted by Laravel 12; PHP 8.6 with Laravel 13 is not tested ([compatibility.md](compatibility.md)).
- Embedded relations do not support laravel-mongodb's relation aggregates (`withCount()`, `withSum()`, ...); `increment()` / `decrement()` on an embedded model fire `saving` / `saved` as well ([UPGRADE-4.0.md](../../UPGRADE-4.0.md#relation-aggregates-and-embedded-increments)).
