# External writes through a change stream: `mongo-sync:watch` (F22)

Status: **experimental, opt-in proof of concept** (not covered by SemVer). Nothing runs unless you start the
command. Without it, writes made outside the package (raw driver calls, other services, `mongosh`, imports) are not
propagated to the targets, as in 4.1.

## What it does

`mongo-sync:watch` opens one MongoDB change stream on the database of an explicit allowlist of source models and
turns their committed `insert` / `update` / `replace` / `delete` events into the target sync the package performs
for its own writes: for every embedded relationship with a target, `SyncTargetJob` runs inline, reloads the stored
source, writes its mini model on the targets it references and removes it from the targets it stopped
referencing.

<!-- docs-check:skip-php -->
```php
// config/laravel-mongo-auto-sync.php
'change_streams' => [
    'models' => [App\Models\Article::class],          // the allowlist (or --model, repeatable)
    'state_collection' => 'mongo_sync_stream_state',   // resume tokens, one document per --name
],
```

```bash
php artisan mongo-sync:watch                                   # forever, from the stored checkpoint (or from now)
php artisan mongo-sync:watch --model='App\Models\Article' --name=articles
php artisan mongo-sync:watch --max-events=1000 --timeout=300  # bounded run (cron, tests)
php artisan mongo-sync:watch --reset                           # forget the checkpoint, start from now
```

Exit codes: `0` stopped by `--max-events` / `--timeout`; `1` configuration, topology or sync error (the failed
event was not checkpointed and is processed again on the next start); `2` resync required (see below). Run it under
a process supervisor that restarts it on `1` and alerts on `2`.

## Requirements and topology

- A **replica set or a sharded cluster**: change streams do not exist on a standalone server; the command fails
  fast there (exit `1`, "needs a replica set or a sharded cluster").
- All allowlisted models on the **same MongoDB connection** (one database per adapter); tenant contexts
  (`context_resolver`) are refused. Run one adapter (one `--name`) per database. Do not run two adapters with the
  same `--name`.
- **Pre-images** on every watched collection, for moves, replaces and deletes:
  `db.runCommand({collMod: "articles", changeStreamPreAndPostImages: {enabled: true}})` (MongoDB 6.0+). Without a
  pre-image the adapter cannot know which targets a delete / replace / reference change left, and it stops with exit
  `2` instead of leaving copies behind.
- **Least-privilege role** for the adapter's user: `changeStream` and `find` on each allowlisted collection, `find`
  and `update` on the target collections (the sync writes them), `find`, `insert`, `update`, `remove` on the state
  collection. Example:

  ```js
  db.createRole({role: "mongoSyncWatch", privileges: [
    {resource: {db: "app", collection: "articles"},   actions: ["changeStream", "find"]},
    {resource: {db: "app", collection: "categories"}, actions: ["find", "update"]},
    {resource: {db: "app", collection: "mongo_sync_stream_state"}, actions: ["find", "insert", "update", "remove"]},
  ], roles: []})
  ```

- **Oplog window** longer than the longest downtime of the adapter; size the pre-image retention
  (`changeStreamOptions.preAndPostImages.expireAfterSeconds`) to the same window.

## Delivery guarantees and limits

- **At-least-once, no exactly-once.** The resume token of an event is stored only after the sync of that event
  completed (the `ChangeEventSynced` event fires in between). A crash before the checkpoint replays the event on
  restart; duplicates are harmless because the sync reloads the stored source and rewrites the same copies
  (idempotent). While idle the post-batch resume token is stored, so a restart does not rescan filtered history.
- **Resync required (exit `2`)**: drop or rename of a watched collection, `dropDatabase`, `invalidate`, a resume
  token that is no longer in the oplog, a missing or expired pre-image. The checkpoint is not moved, so the adapter
  keeps stopping until an operator reconciles the targets with `mongo-sync:analyse --fix` and restarts it with
  `--reset` (which starts from now: writes between the failure and the reset are covered only by the analyse run).
- **Loops**: only allowlisted source collections are watched; when a target collection is watched too (it is also
  a source), an update that changes nothing but fields the sync writes there (the `methodOnTarget` of a watched
  relationship that targets it, `_sync_refs`, `updated_at`) is skipped. Writes made by the package itself (`storeWithSync()`...)
  are seen too and synced again (idempotent, but it doubles the target writes of those operations).
- **Consistency**: eventual. Each event reloads the current source, so a burst of updates is applied in order and
  converges to the last state; between an external write and its event the targets are stale. Ordering across
  collections follows the oplog of one database.
- **Not covered**: referenced (`HasOne` / `HasMany`) children and their `onParentDelete` policy, declared nested
  targets, `target_additional_data` (the mini model is built from the stored source), tenant databases, writes to
  other databases, SQL (no replication to or from SQL databases). Not a replacement for `mongo-sync:analyse`: keep
  the periodic reconciliation as the safety net.
- **Resource overhead**: one open cursor and connection per adapter, one `find` of the source plus one lookup and
  up to two updates per relationship and event, one write to the state collection per event, and the storage of
  pre-images on the server (roughly one extra copy of each changed document for the retention window).

## Tests

`tests/ChangeStreams/WatchCommandTest.php`. On a replica set (MongoDB 8.0, single node): raw driver insert /
update / replace / delete bypassing Eloquent, restart and resume from the checkpoint, crash before the checkpoint
(event replayed, idempotent), duplicate delivery, missing pre-image, drop of a watched collection, lost resume
token, loop suppression. On a standalone server: fail fast. On any topology: the adapter logic fed with events of
the server's shape (`FakeChangeStream`), error mapping, configuration checks.
