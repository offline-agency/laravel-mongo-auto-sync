# Upgrading from 4.1 to 4.2 (Unreleased)

No code change is required. Read the points below before deploying.

## 1. New fields in stored documents (stale-write protection)

Sources of target sync (an `MDModel` with an `EmbedsOne` / `EmbedsMany` relationship that has a target) store `_sync_revision` (an integer incremented by every write through the model) and `_sync_epoch` (a random token set on insert); target documents store `_sync_refs` (the revision of each copy written on them). They make target writes conditional, so a stale writer never overwrites the copy of a newer state of the source: see [docs/4.x/concurrency.md](docs/4.x/concurrency.md).

- No migration: documents written by 4.1 get the fields with their next write and count as older than any revision until then.
- `_sync_epoch` and `_sync_refs` are hidden from `toArray()` / `toJson()`; `_sync_revision` is visible. Code that compares whole stored documents (fixtures, snapshots) must ignore the three fields.
- Do not write these fields yourself; a document copied into another database keeps them (its revisions stay its own).
- Each `storeWithSync()` / `updateWithSync()` that writes targets synchronously reads the revision of the saved source once more.
- `destroyWithSync()` removes the target copies after the delete query (4.1: right before it): a `deleted` listener sees the copies still on the targets.
- Queues: jobs queued by 4.1 run unchanged. Before a rollback to 4.1, drain the queues (jobs queued by 4.2 carry payload version 3); 4.1 ignores the new fields, which can be removed with `$unset`.

## 2. `EmbedsOne` targets on the synchronous path (opt-in)

Up to 4.1 the synchronous path never removed a source from an `EmbedsOne` target (when the source stops referencing it, or is deleted), while the background path did (3.x behaviour, see the 4.0 / 4.1 known issues). This stays the default. To get the behaviour of the background path on the synchronous path too:

```php
// config/laravel-mongo-auto-sync.php
'clean_embeds_one_targets' => true, // or MONGO_AUTO_SYNC_CLEAN_EMBEDS_ONE_TARGETS=true
```

With the option, a source moved from target A to B, set to `null` or deleted is removed from the `EmbedsOne` of A (only when A still holds the copy of that source). Applications that relied on the copy staying there (for example to show the last known parent of an orphan) must keep the option off.

## 3. Exception message of a non-writable referenced field

`InvalidRequestException("Field ... is not writable in relationship ...")` quotes a field name made of `[A-Za-z0-9_.-]` (up to 64 characters) as before (`'is_admin'`); any other key of the payload is shown as a JSON string of its first 64 characters (`"title\n..."`, control and non-ASCII characters escaped) followed by `...` when it is longer, so a client key cannot forge a log line.
