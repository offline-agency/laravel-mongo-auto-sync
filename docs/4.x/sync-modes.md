# Synchronous vs background sync

Target sync runs in one of two modes, chosen for the whole application by `use_background_sync` (`MONGO_AUTO_SYNC_BACKGROUND_SYNC`, default `false`). Sources: `src/Traits/RelationshipMongoTrait.php` (synchronous), `src/Observers/MongoAutoSyncObserver.php` and `src/Jobs/SyncTargetJob.php` (background).

## Comparison

| | Synchronous (default) | Background (`use_background_sync=true`) |
| --- | --- | --- |
| Who writes the targets | the `*WithSync` call, before it returns | a queue worker running `SyncTargetJob` |
| Consistency of targets | updated when the call returns | **eventually consistent** |
| Copy built from | the request values (stored values for non-editable fields) and `target_additional_data` | the **stored** source when the job runs, and the call's `target_additional_data` for the mini model's items |
| Plain `save()` / `delete()` | targets not touched | the observer dispatches jobs when references or fields changed |
| Jobs per call | none | at most one per relationship; none when nothing changed |
| `destroyWithSync()` and `EmbedsOne` inverses | not cleaned (3.x behaviour) | cleaned |
| `updateWithSync()` dropping an `EmbedsOne` inverse | not cleaned | cleaned |
| Inside a transaction | target writes join it | the job is queued at commit, dropped on rollback (`ShouldQueueAfterCommit`) |
| Failure of a target write | the call throws; the source stays written unless `'transaction' => true` | the job fails and the queue retries it |
| Process crash after the source write | n/a | the job is lost (no durable outbox) |
| Requires | nothing | a running worker ([queue-workers.md](queue-workers.md)) |

Limits shared by both modes (nested targets, concurrent writes of the same source) are in [consistency.md](consistency.md) and [known-limitations.md](known-limitations.md).

## Choosing

- **Synchronous** when readers expect the targets to be up to date right after the write (for example a tag page rendered after saving a post), when the fan-out per write is small, or when you need the target writes in the same transaction as the source.
- **Background** when a write can reach many targets or large target documents ([performance.md](performance.md)), when request latency matters more than immediate consistency of the copies, or when plain `save()` calls must also propagate.

Switching mode needs no data migration: both modes store the same documents. When enabling background sync, start the workers first; when disabling it, let the queue drain.

## Background mode in detail

- The observer (registered on every `MDModel` when it boots) reacts to `saved` and `deleted`. For each relationship with a target it compares the stored references before and after the save and dispatches `SyncTargetJob::dispatchFor($source, $method, $relation, $currentTargetIds, $removedTargetIds)` on `queue_connection` / `queue_name`.
- `storeWithSync()` / `updateWithSync()` run inside `withCoalescedTargetSync()`: whatever the number of saves inside the call, one job per relationship carries the final references and every reference left on the way. Group your own saves the same way. Without it, each plain `save()` queues its own job:

  ```php
  $copy = fn (Tag $tag) => ['ref_id' => (string) $tag->id, 'name' => $tag->name, 'slug' => $tag->slug];

  // before: two saves, two jobs for 'tags'
  $post->tags = [$copy($first)];
  $post->save();                  // job 1: add the post to $first
  $post->tags = [$copy($second)];
  $post->save();                  // job 2: remove the post from $first, add it to $second
  ```

  With coalescing the same saves queue one job, dispatched when the callback returns:

  ```php
  $post->withCoalescedTargetSync(function (Post $post) use ($copy, $first, $second) {
      $post->tags = [$copy($first)];
      $post->save();
      $post->tags = [$copy($second)];
      $post->save();
  });                             // one job for 'tags': add the post to $second, clean $first
  ```

  Both versions end with the same documents (each job rebuilds the copy from the stored post); coalescing saves the queue round trips and the intermediate writes.

- The job payload holds ids, the four relation keys it reads (`modelTarget`, `methodOnTarget`, `modelOnTarget`, `typeOnTarget`), the mini model's `target_additional_data` values and the database context (`SyncContext`): no request data, no serialised model.
- A call that changes only `target_additional_data` (no field, no reference) dispatches no job: the override reaches the targets with the next change of the source.

## Disabling target sync for one operation

Valid in both modes. The source and its own relationships are written, events fire, validation runs; only the targets of **this model instance** are left alone ([#45](https://github.com/offline-agency/laravel-mongo-auto-sync/issues/45), [#47](https://github.com/offline-agency/laravel-mongo-auto-sync/issues/47)).

```php
$post->updateWithSync($request, [], ['sync_targets' => false]);
$post->destroyWithSync(false);   // deletes the post only: targets and referenced children untouched

$post->withoutTargetSync(function (Post $post) {
    $post->title = 'Draft';
    $post->save();               // no target write, no SyncTargetJob
});
```

Scopes nest and are restored after an exception; other models saved inside the callback keep syncing. Jobs queued by **earlier** operations are not cancelled: they rebuild the copy from the stored source, so they can still propagate values written with the switch off.
