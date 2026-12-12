# Queue workers for background sync

With `use_background_sync=true` every target write is a queued `OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob` (source: `src/Jobs/SyncTargetJob.php`). Without a worker, targets are never updated.

## Run a worker

Jobs go to `queue_connection` / `queue_name`. Both default to `null`: the application's default connection and that connection's default queue (usually `default`). To give sync jobs their own queue, set it first:

```dotenv
MONGO_AUTO_SYNC_BACKGROUND_SYNC=true
MONGO_AUTO_SYNC_QUEUE_CONNECTION=redis
MONGO_AUTO_SYNC_QUEUE_NAME=mongo_auto_sync
```

Then run a worker on the same pair:

```bash
php artisan queue:work redis --queue=mongo_auto_sync --tries=3 --backoff=10
```

Without `MONGO_AUTO_SYNC_QUEUE_NAME` the jobs go to the default queue, and a worker started with `--queue=mongo_auto_sync` never sees them.

- Any Laravel queue driver works (database, Redis, SQS, Beanstalkd). With the `sync` driver the job runs inside the request (after the commit of an open transaction), which removes the latency but not the job semantics.
- Keep workers alive with your process manager (Supervisor, systemd) or Laravel Horizon, as for any Laravel queue.
- A dedicated queue keeps sync jobs from waiting behind slow application jobs, and lets you size its workers by the fan-out of your writes ([performance.md](performance.md)).

## Retries and failed jobs

`SyncTargetJob` declares no `$tries`, `$backoff`, `$timeout` or `retryUntil()`: the worker's options and the queue connection's `retry_after` apply. Laravel's default is one attempt: pass `--tries` to retry.

A job fails when:

| Exception | Cause | What a retry does |
| --- | --- | --- |
| `ConstrainedWriteMissedException` | a target left its model's global scopes between the lookup and the write | skips that target (it is no longer in scope) |
| `SyncContextException` | the source's connection now points to another database, an unknown tenant, or a 4.0 pre-release job while a `context_resolver` is configured | fails again until the context is fixed: nothing is written |
| `InvalidConfigurationException` | the relationship or a target scope is invalid (for example a `groupBy` scope) | fails again until the model is fixed |
| a MongoDB / network error | the database was unavailable | runs the whole sync again |

Failed jobs land in `failed_jobs` as usual. Because the job is idempotent (below), `php artisan queue:retry all` (or a specific id) is always safe. Repair anything the queue could not deliver with `php artisan mongo-sync:analyse --fix` or `mongo-sync:sync-collection` ([console-commands.md](console-commands.md)).

## Idempotency

A job carries ids, not data, and re-reads the source when it runs:

1. the source is reloaded by its exact stored `_id`;
2. the targets to fill are its payload targets **still referenced** by the stored source; the targets to clean are every other payload target;
3. removals run first, then one upsert that replaces the copy of the source with one built from the stored source;
4. a deleted source only cleans.

Running a job twice, or out of order with a newer job of the same source, therefore converges to the stored state of the source; a stale job never re-adds a reference removed meanwhile. Jobs of different sources writing the same target do not overwrite each other (atomic updates). Limits: two jobs of the **same** source running at the same time are not ordered, and each carries the `target_additional_data` of its own call ([consistency.md](consistency.md)).

## Transactions

`SyncTargetJob` implements `ShouldQueueAfterCommit`: dispatched inside a transaction, it is queued when the transaction commits and dropped when it rolls back, whatever the queue connection's `after_commit`. See [transactions.md](transactions.md) for the laravel-mongodb caveat on failed `transaction()` callbacks.

## Deploys

- **`php artisan queue:restart`** after every deploy, as for any Laravel worker: workers keep the old code and config in memory.
- Workers also cache, per process, the default collation of each target collection. After dropping and recreating a target collection with another default collation, restart the workers or call `OfflineAgency\MongoAutoSync\Helpers\IdBatch::flushCollations()`.
- **Drain the queue before upgrading** across payload changes: 3.x jobs cannot be unserialised by 4.x, and 4.0 pre-release jobs (payload version 1) fail when a `context_resolver` is configured ([../tenancy.md](../tenancy.md#payload-versions-and-upgrading)).
- Disabling background sync does not cancel queued jobs: let them run.

## Monitoring

- Queue depth and age of the oldest job on the sync queue tell you how stale the copies can be.
- `failed_jobs` entries for `SyncTargetJob` mean copies were not written: retry them, then run `mongo-sync:analyse` (exit code 1 on anomalies) in a scheduled check.
- `MONGO_AUTO_SYNC_LOGGING=true` logs every `storeWithSync` / `updateWithSync` call at `debug` level; it does not log jobs.
