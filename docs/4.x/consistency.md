# Consistency model

What the package guarantees about the embedded copies, and where they can drift. Read it before relying on copies for anything stronger than display. Sources: `src/Traits/MainMongoTrait.php`, `src/Relationships/TargetWriter.php`, `src/Jobs/SyncTargetJob.php`, `src/Observers/MongoAutoSyncObserver.php`.

## Source of truth

The **source document is the source of truth**; copies on targets are projections of it. Every repair path (the background job, `mongo-sync:analyse --fix`, `mongo-sync:sync-collection`) rebuilds copies from the stored source and never the other way round.

## Synchronous mode

- The call validates the whole request first: deterministic errors (missing keys, bad JSON, unknown ids) throw **before anything is written**.
- Then it writes the source once, the targets, then the referenced children. Without `'transaction' => true`, an error after the source write (database error, `ConstrainedWriteMissedException`, `ReferencedConflictException`) leaves the earlier writes in place: the call throws, the copies can be partially updated. Reload the model after a failed call; with the option, everything rolls back ([transactions.md](transactions.md)).
- When the call returns successfully, every target in scope holds the new copy.

## Background mode: eventual consistency

- When the call returns, the source is written and a job is queued (at commit, inside a transaction). Targets are updated when a worker runs it: readers can see the previous copy until then.
- A job is **idempotent**: it re-reads the source, removes before upserting, and only fills targets the stored source still references. Retrying it, or running an older job after a newer one, converges to the stored state of the source ([queue-workers.md](queue-workers.md#idempotency)).
- Coalescing keeps one job per relationship per call, in memory. A process crash between the source write and the dispatch **loses the job**: there is no durable outbox ([design, not implemented](../architecture/durable-sync-delivery.md)). Detect and repair with `mongo-sync:analyse --fix`.

## Concurrency

| Situation | Result |
| --- | --- |
| Two different sources update their copies on the same target | both copies are kept: each write is one atomic update of the target |
| The same source is synced twice concurrently (two requests, or two jobs) | **not ordered**: the older copy can win on a target ([roadmap B](../compatibility/roadmap.md#b-concurrency-p1)); the next sync of the source fixes it |
| `target_additional_data` of two calls of the same source | each job carries its own call's override: an older override can win |
| A call that changes only `target_additional_data` (background) | no job is dispatched: the override reaches the targets with the next change of the source |
| An `EmbedsOne` inverse written by two sources | last writer wins, as in laravel-mongodb |
| A target leaves its global scope during the sync | `ConstrainedWriteMissedException`; the target is not written and its old copy stays |
| A referenced child changes owner during the parent's write | not written (`ReferencedConflictException`); see [../referenced-relationships.md](../referenced-relationships.md#concurrency) |
| Two requests update the same referenced child | last write wins, unless the payload sends `_sync_revision` (optimistic concurrency) |

Stale-write protection for embedded copies (versioned projections) is a design, [not implemented](../architecture/stale-write-protection.md). If concurrent writes of the same source are common in your application, serialise them (for example a cache lock per source id around `updateWithSync()`), or re-sync the source after the burst.

## Known drift sources

- The synchronous `updateWithSync()` / `destroyWithSync()` do not clean `EmbedsOne` inverses (3.x behaviour); the background path does.
- Nested targets (level > 1) are never synchronised.
- Writes outside the package (raw queries, `Model::query()->update()`, other services, `mongosh`) do not reach the copies.
- Plain `save()` / `delete()` in synchronous mode, and operations run with `sync_targets => false` / `withoutTargetSync()` / `destroyWithSync(false)`.
- A target outside its model's global scope is never written, so its copy can stay stale.
- Jobs queued by earlier operations still run after a `withoutTargetSync()` and can propagate values written with the switch off.

## Detecting and repairing drift

- `php artisan mongo-sync:analyse` checks that every reference points to an existing target that embeds the source back (exit code 1 on anomalies). It does not compare the copied values and is not a consistent snapshot.
- `--fix` dispatches one `SyncTargetJob` per source and relation with a missing back reference; deleted targets are never recreated.
- `php artisan mongo-sync:sync-collection "App\Models\Post"` re-dispatches a job for every post, which also refreshes stale values.

Details: [console-commands.md](console-commands.md). The full list of known issues is in [known-limitations.md](known-limitations.md).
