# Durable background sync (outbox)

Opt-in since the release after 4.1.0 (roadmap F09; design: [durable-sync-delivery.md](../architecture/durable-sync-delivery.md)). It changes nothing unless `durable_sync` is set: by default, background sync pushes `SyncTargetJob` to the queue exactly as in 4.1.

## The gap it closes

With `use_background_sync=true` and no outbox, the target sync a write owes lives in memory until the job is pushed. If the process dies (or the queue push fails) after the source write and before the push, nothing records that the targets are owed a copy: they stay stale until `mongo-sync:analyse --fix` or `mongo-sync:sync-collection` repairs them. `tests/Outbox/DurableOutboxTest.php` reproduces it with a queue whose push fails.

## How it works

- With `durable_sync => 'outbox'`, every write that owes a target sync (the `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` operations, and a plain `save()` / `delete()` of a model with an embedded relation that has a target) runs in a MongoDB transaction on the model's connection, and the observer writes one **intent** per relationship in the collection `mongo_sync_outbox` of the source's database, in that transaction, instead of pushing a job. A rolled-back write leaves no intent; a committed write always has its intents. Inside a transaction you opened (`DB::connection('mongodb')->transaction(...)`), the write and its intents join it.
- An intent holds the same `SyncTargetJob` the queue would get (source class and stored id, relation keys, target ids to fill and to clean, the database context `{connection, database, tenant}`, and the `target_additional_data` of the relation's mini model), serialised as a queue payload. No request data.
- `php artisan mongo-sync:outbox` applies the intents: it claims one atomically (`findOneAndUpdate`, with a lease), runs its job in the worker process (the job reloads the stored source, as on the queue), then marks it `done`. Failures are retried with exponential backoff; after `max_attempts` the intent becomes a **dead letter**. Applied intents are deleted after `retention_days`.
- `mongo-sync:analyse --fix` and `mongo-sync:sync-collection` record their repairs as intents too (operation `repair`).

Intent document (raw):

| Field | Meaning |
| --- | --- |
| `_id` | idempotency key: SHA-256 of the context (connection, database, tenant), source class, stored source id, relation, operation (`save`, `delete`, `repair`), source revision (`_sync_revision` when the source has one, otherwise `null`) and the change id generated for the write. Inserted with an upsert (`$setOnInsert`): replaying the same insert never creates a second intent. |
| `context`, `source_class`, `source_id`, `method`, `operation`, `revision`, `change_id`, `current_ids`, `removed_ids` | what the intent synchronises (readable for operators) |
| `job` | the serialised `SyncTargetJob` |
| `status` | `pending`, `processing` (leased), `done`, `dead` |
| `attempts`, `next_attempt_at` | claims so far, and when the intent is due |
| `lease_owner`, `lease_expires_at` | the worker holding it and until when |
| `last_error` | `{class, code, at}` of the last failure. The exception message is never stored: it can quote the application's values. |
| `created_at`, `updated_at`, `done_at`, `expire_at` | timestamps; `expire_at` = `done_at` + `retention_days` |

## Setup

1. Use a replica set or a sharded cluster (transactions). On a standalone server, see [Standalone servers](#standalone-servers).
2. Create the indexes once per database that holds sources (no migration is generated, nothing is created implicitly):

   ```bash
   php artisan mongo-sync:outbox --setup                      # the default connection
   php artisan mongo-sync:outbox --setup --connection=tenant --tenant=acme --tenant=globex
   ```

   It creates `mongo_sync_outbox_due`, `mongo_sync_outbox_lease` and `mongo_sync_outbox_retention` (context + status + `next_attempt_at` / `lease_expires_at` / `expire_at`). Running it again is harmless. The collection itself is created by MongoDB on the first intent; create it beforehand (`db.createCollection('mongo_sync_outbox')`) if your deployment does not allow creating a collection inside a transaction.
3. Deploy the worker (below), then turn the option on:

   <!-- docs-check:skip-php -->
   ```php
   // config/laravel-mongo-auto-sync.php
   'use_background_sync' => true,
   'durable_sync' => 'outbox',          // or MONGO_AUTO_SYNC_DURABLE_SYNC=outbox
   'outbox' => [
       'collection' => 'mongo_sync_outbox',
       'max_attempts' => 5,
       'backoff_seconds' => 10,          // delay after the n-th failure: min(10 * 2^(n-1), max_backoff_seconds)
       'max_backoff_seconds' => 3600,
       'lease_seconds' => 60,            // longer than the slowest job
       'retention_days' => 7,
   ],
   ```

   Intents written before a worker runs simply wait for it.

The database user needs `find`, `insert`, `update`, `remove` on `mongo_sync_outbox` (and `createIndex` for `--setup`).

## Worker and cron

```bash
php artisan mongo-sync:outbox                       # long-running: batches of --limit, sleeps --sleep seconds when idle
php artisan mongo-sync:outbox --once --limit=500    # one batch (cron / scheduler)
php artisan mongo-sync:outbox --stop-when-empty     # drain and exit
php artisan mongo-sync:outbox --connection=tenant --tenant=acme   # a tenant database (inside the context_resolver)
php artisan mongo-sync:outbox --requeue-dead        # dead letters back to pending, attempts reset
```

Options: `--connection=*` (default: the default connection), `--tenant=*` (needs `context_resolver`), `--once`, `--limit=100`, `--lease=` (default `lease_seconds`), `--sleep=5`, `--max-batches=0` (0: no limit), `--stop-when-empty`, `--setup`, `--requeue-dead`. Each batch also prunes the applied intents past their retention. Run it under a process supervisor, or from the scheduler with `--once` (overlapping runs are safe). The queue worker is no longer needed for package jobs while the option is on (jobs already queued before enabling it still need one to drain).

A worker reads only the intents of its connection name, of the database that connection points to, and of its tenant (`null` without `--tenant`): the intents of a tenant are never processed in another tenant's context.

## Guarantees

- **Atomic intent** (strict mode, replica set): the source write and its intents commit or roll back together.
- **At-least-once delivery**: an intent stays until a worker has run its job and acknowledged it. A worker that dies after running the job and before the acknowledgement leaves the intent `processing`; when the lease expires another worker runs it again. The job is idempotent: it reloads the stored source and replaces the copy, so a second run leaves the same state.
- **Lease ownership**: only the worker holding a valid lease can mark an intent `done` or failed; a worker whose lease was taken over gets `stale` and changes nothing.
- **Concurrent workers**: a claim is a single `findOneAndUpdate`; two workers never hold the same intent at the same time.
- **Bounded retries**: an intent whose job keeps failing, or whose lease keeps expiring (a worker crashing on it), becomes a dead letter after `max_attempts` claims and stays visible until `--requeue-dead` or manual action.

## Non-guarantees

- **No exactly-once**: a job can run more than once (lease expiry, crash before the acknowledgement). Only the idempotency of the job makes that safe; custom code reacting to target writes must tolerate it.
- **No ordering** between intents of the same source beyond "oldest due first"; since each job reloads the current source, an older intent run late writes the current state. The concurrency limits of background sync are unchanged ([roadmap B](../compatibility/roadmap.md#b-concurrency-p1)).
- **No cross-collection atomicity of the target writes**: a job writes several targets with separate updates; a crash in between leaves some targets updated and others not until the intent is retried. Intents of different relationships of one write are independent.
- **Latency**: targets are updated when a worker runs, not when the request ends (as with the queue).
- **Clocks**: due dates and leases are computed by the worker with its own clock; keep the workers' clocks in sync (NTP) and the lease longer than the slowest job plus the skew.
- Raw writes (`Model::query()->update()`, writes outside the package) record no intent, as they dispatch no job today. Nested targets (level > 1) are not synchronised, as on the queue.
- A plain `save()` / `delete()` of such a model now runs in a transaction: it is subject to transaction limits (60 s default lifetime, 16 MB oplog entry) and to `TransientTransactionError`s, which are not retried for a plain save.

## Standalone servers

Strict mode (`'outbox'`) fails closed: on a standalone server (detected from the driver's topology, no extra command), every write that would owe an intent throws `DurableSyncException` before anything is written. There is no silent downgrade.

`'outbox_best_effort'` must be configured explicitly to run on a standalone server: the intent is written by the observer right after the source write, without a transaction. A crash between the two writes loses the intent (the 4.1 gap, narrowed to two consecutive writes of the same process); a failure after the source write leaves the source without an intent. On a replica set, `'outbox_best_effort'` behaves as `'outbox'`.

## Cost

Measured as commands (`tests/Outbox/OutboxDeliveryTest.php`, "enqueue overhead"): compared with queued background sync, a `storeWithSync()` with one relationship with a target sends one more `update` (the intent upsert) and one `commitTransaction`; no extra read. The queue push itself is gone. The transaction holds the source and the intent documents until the commit.

## Disable and roll back

1. Set `durable_sync` back to `false`: new writes push jobs to the queue again (start a queue worker).
2. Drain the outbox: `php artisan mongo-sync:outbox --stop-when-empty` for every connection / tenant, and look at the dead letters (`db.mongo_sync_outbox.find({status: 'dead'})`): requeue them or repair with `mongo-sync:analyse --fix`.
3. Drop the collection when it is empty of pending work: `db.mongo_sync_outbox.drop()`. The package never drops it.

The stored source documents are not changed by the option: turning it on or off needs no data migration.
