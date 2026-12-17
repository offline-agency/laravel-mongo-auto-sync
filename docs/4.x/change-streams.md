# External writes through a change stream: `mongo-sync:watch` (F22)

Status: **supported, opt-in** (since 4.5.0). Nothing runs unless you start the command. Without it, writes made
outside the package (raw driver calls, other services, `mongosh`, imports) are not propagated to the targets, as in
4.1.

## What it does

`mongo-sync:watch` opens one MongoDB change stream on the database of an explicit allowlist of source models and
turns their committed `insert` / `update` / `replace` / `delete` events into the target sync the package performs
for its own writes: for every embedded relationship with a target, `SyncTargetJob` runs inline, reloads the stored
source, writes its mini model on the targets it references and removes it from the targets it stopped
referencing. Every copy is stamped with the source revision, so the stale-write protection of
[concurrency.md](concurrency.md) applies to the copies the adapter writes too.

<!-- docs-check:skip-php -->
```php
// config/laravel-mongo-auto-sync.php
'change_streams' => [
    'models' => [App\Models\Article::class],          // the allowlist (or --model, repeatable)
    'state_collection' => 'mongo_sync_stream_state',   // resume token, lease and status of each --name
    'failed_collection' => 'mongo_sync_stream_failures',
    'on_failure' => 'stop',                            // or 'dead_letter'
    'event_attempts' => 3,
    'lease_seconds' => 30,
    'reconnect_attempts' => 10,                        // null = retry forever
    'backoff_ms' => 500,
    'max_backoff_ms' => 30000,
    'max_await_ms' => 1000,
    'check_pre_images' => true,
    'log_channel' => null,                             // e.g. 'stack': warnings and errors
    'log_level' => 'warning',                          // 'info': every event too
],
```

```bash
php artisan mongo-sync:watch                                   # forever, from the stored checkpoint (or from now)
php artisan mongo-sync:watch --model='App\Models\Article' --name=articles
php artisan mongo-sync:watch --wait                            # stand by while another process runs the stream
php artisan mongo-sync:watch --memory=256 --timeout=3600       # recycle the process (the supervisor restarts it)
php artisan mongo-sync:watch --max-events=1000 --timeout=300   # bounded run (cron, tests)
php artisan mongo-sync:watch --reset                           # forget the checkpoint, start from now
php artisan mongo-sync:watch --status [--json]                 # checkpoint, lease, lag and failures of each stream
```

Exit codes: `0` stopped by `--max-events`, `--timeout`, `--memory`, `SIGTERM` / `SIGINT` / `SIGQUIT`, or after
`--status`; `1` configuration, topology, lease or sync error (the failed event was not checkpointed and is processed
again on the next start); `2` resync required (see below). Run it under a process supervisor that restarts it on `0`
and `1` and alerts on `2`.

## Requirements and topology

- A **replica set or a sharded cluster**: change streams do not exist on a standalone server; the command fails
  fast there (exit `1`, "needs a replica set or a sharded cluster").
- All allowlisted models on the **same MongoDB connection** (one database per stream); tenant contexts
  (`context_resolver`) are refused. Run one stream (one `--name`) per database.
- **Pre-images** on every watched collection that has relationships with a target, for moves, replaces and deletes:
  `db.runCommand({collMod: "articles", changeStreamPreAndPostImages: {enabled: true}})` (MongoDB 6.0+). The command
  checks them when it starts and refuses to run without them (exit `1`; `check_pre_images: false` turns the check off,
  then an event that needs a missing pre-image stops the stream with exit `2` instead of leaving copies behind).
- **Least-privilege role** for the adapter's user: `changeStream`, `find` and `update` on each allowlisted collection
  (the adapter gives external writes a revision, see below), `find` and `update` on the target collections (the sync
  writes them), `find`, `insert`, `update` on the state collection and `insert` on the failed collection. Example:

  ```js
  db.createRole({role: "mongoSyncWatch", privileges: [
    {resource: {db: "app", collection: "articles"},   actions: ["changeStream", "find", "update"]},
    {resource: {db: "app", collection: "categories"}, actions: ["find", "update"]},
    {resource: {db: "app", collection: "mongo_sync_stream_state"}, actions: ["find", "insert", "update"]},
    {resource: {db: "app", collection: "mongo_sync_stream_failures"}, actions: ["find", "insert"]},
  ], roles: []})
  ```

- **Oplog window** longer than the longest downtime of the adapter; size the pre-image retention
  (`changeStreamOptions.preAndPostImages.expireAfterSeconds`) to the same window.

## Running it in production

**One active process per stream, any number standing by.** A stream is owned through a lease stored with its
checkpoint (`lease_seconds`, renewed every third of it, on the server's clock). A second process with the same
`--name` exits `1` ("is run by …"), or with `--wait` stands by and takes over as soon as the owner stops (it gives
the lease up on a clean stop) or stops renewing it (crash, network partition, a paused container). A process whose
lease was taken over stops at its next checkpoint without moving it.

Supervisor (one active, one standby):

```ini
[program:mongo-sync-watch]
command=php /app/artisan mongo-sync:watch --wait --memory=256
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autorestart=true
stopsignal=TERM
stopwaitsecs=60
```

Kubernetes: a `Deployment` with `replicas: 2`, `command: ["php", "artisan", "mongo-sync:watch", "--wait"]` and a
`terminationGracePeriodSeconds` longer than the slowest event; alert on restarts with exit code `2`.

**Shutdown.** `SIGTERM`, `SIGINT` and `SIGQUIT` (with the `pcntl` extension) let the event in progress finish, store
its checkpoint, give the lease up and exit `0`. `--memory` and `--timeout` stop the same way.

**Transient errors.** Network errors, a failover (`NotWritablePrimary`, `PrimarySteppedDown`, …) and errors the server
labels `ResumableChangeStreamError` / `RetryableWriteError` reopen the stream from the last checkpoint after an
exponential backoff with jitter (`backoff_ms` doubling up to `max_backoff_ms`); the event in progress is replayed.
After `reconnect_attempts` consecutive failures the command exits `1` (`null`: it keeps retrying). Each reopening
fires `ChangeStreamReconnecting` (stream, attempt, delay, exception).

**Events whose sync fails.** A sync that throws (a target rejecting the write, a growth limit, a listener) is retried
`event_attempts` times with the same backoff, then `ChangeEventFailed` fires and:

- `on_failure: 'stop'` (default): the command exits `1` without the checkpoint of that event. The supervisor starts
  it again and the event is retried; it keeps stopping there until the cause is fixed. Nothing is skipped.
- `on_failure: 'dead_letter'`: the event is stored in `failed_collection` (stream, resume token, operation,
  collection, document key, error, attempts, time) and the stream goes on. Repair the targets of those documents with
  `mongo-sync:analyse --fix` (or `--ids`), then delete the entries.

**Monitoring.** `mongo-sync:watch --status` (or `--status --json` for a probe) shows, per stream: the collections,
the process holding the lease and until when, the time of the last processed event and the lag since it, the last
checkpoint and the number of dead-lettered events. Alert on a lag that grows while writes happen, on a lease nobody
holds, on failures above zero, and on exit code `2`. With `log_channel` set, warnings (reconnects, retries,
dead letters) and errors are logged there with the stream name; `log_level: 'info'` logs every event.

## Delivery guarantees and limits

- **At-least-once, no exactly-once.** The resume token of an event is stored only after the sync of that event
  completed (the `ChangeEventSynced` event fires in between). A crash before the checkpoint replays the event on
  restart; duplicates are harmless because the sync reloads the stored source and rewrites the same copies
  (idempotent). While idle the post-batch resume token is stored, so a restart does not rescan filtered history.
- **External writes are ordered with the package's writes.** The copies on a target are stamped with the revision of
  the source (`_sync_revision`), which every write through the model increments; a write made outside the model
  does not. Before syncing such a write (an `insert` without a revision, an `update` that does not change it, a
  `replace` that keeps or drops it), the adapter gives the source document the next revision, and an incarnation
  (`_sync_epoch`) when it has none, in an update conditional on the revision it read. Its copies then replace the
  copies of every earlier state, including a reference removed and added back and a replacement that dropped the
  bookkeeping fields, and a write of the package that lands in between still wins. That update comes back on the
  stream and is skipped. Writes through the model are synced as they are, with their own revision.
- **Resync required (exit `2`)**: drop or rename of a watched collection, `dropDatabase`, `invalidate`, a resume
  token that is no longer in the oplog, a missing or expired pre-image. The checkpoint is not moved, so the command
  keeps stopping until an operator reconciles the targets with `mongo-sync:analyse --fix` and restarts it with
  `--reset` (which starts from now: writes between the failure and the reset are covered only by the analyse run).
- **Loops**: only allowlisted source collections are watched; when a target collection is watched too (it is also
  a source), an update that changes nothing but fields the sync writes there (the `methodOnTarget` of a watched
  relationship that targets it, `_sync_refs`, `_sync_revision`, `_sync_epoch`, `updated_at`) is skipped. Writes made
  by the package itself (`storeWithSync()`, …) are seen too and synced again: idempotent, but it doubles the target
  writes of those operations.
- **Event size**: the stream projects every event to what the sync reads (ids, the names of the changed fields, the
  revision and incarnation, the `ref_id`s of the pre-image), so a large document does not make an event exceed the
  16 MB BSON limit, and the values of the changed fields never leave the server.
- **Consistency**: eventual. Each event reloads the current source, so a burst of updates converges to the last
  state; between an external write and its event the targets are stale. Ordering across collections follows the
  oplog of one database.
- **Not covered**: referenced (`HasOne` / `HasMany`) children and their `onParentDelete` policy (reported when the
  command starts), declared nested targets, `target_additional_data` (the mini model is built from the stored
  source), tenant databases, writes to other databases, SQL (no replication to or from SQL databases). Not a
  replacement for `mongo-sync:analyse`: keep the periodic reconciliation as the safety net.
- **Resource overhead**: one open cursor and connection per stream, one `find` of the source plus one lookup and up
  to two updates per relationship and event, one conditional update of the source per external write, one write to
  the state collection per event, and the storage of pre-images on the server (roughly one extra copy of each
  changed document for the retention window).

## Tests

`tests/ChangeStreams/WatchCommandTest.php`. On a replica set (MongoDB 8.0, single node): raw driver insert /
update / replace / delete bypassing Eloquent, an external replace that drops the bookkeeping fields, a reference
removed and added back, the projection of real events, restart and resume from the checkpoint, crash before the
checkpoint (event replayed, idempotent), duplicate delivery, missing pre-image, drop of a watched collection, lost
resume token, loop suppression. On a standalone server: fail fast. On any topology, with a fake stream: the event
logic, writes through the model, the pre-image check at start, the lease (refusal, standby, takeover, loss),
reconnection after network and failover errors, retries, `stop` and `dead_letter`, shutdown on a signal and on the
memory limit, the status report and the log channel.
