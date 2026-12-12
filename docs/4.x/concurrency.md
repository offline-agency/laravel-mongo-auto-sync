# Concurrency: stale writes of target copies (Unreleased, 4.2)

Target sync writes the mini model of a source on its targets after the source is saved: inside `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` (synchronous path) or in a queued `SyncTargetJob` (background path). Up to 4.1, a writer that had read an older state of the source could write its copy after a writer of a newer state ([roadmap B](../compatibility/roadmap.md#b-concurrency-p1)): the target kept the older values, or got back a copy removed meanwhile. This page states what is guaranteed now, how, and what is not.

## What is guaranteed

For one source document and one relationship with a target, once every writer of the source (requests, jobs, retries) has finished, each target holds the copy of the **latest state of the source that references it**, or no copy if that state does not reference it (or the source was deleted), whatever the order in which the writers ran:

- an older state never overwrites the copy of a newer state (two `updateWithSync()` calls that interleave; a delayed, reordered, retried or duplicated `SyncTargetJob`; a synchronous request racing a job);
- a removed reference is never added back by a stale writer: moving a source A -> B -> C with the jobs run out of order leaves the copy on C only;
- a deleted source is never added back by a writer that read it before the delete (synchronous `destroyWithSync()` or the queued deletion job);
- a document inserted again with the `_id` of a deleted one is synced as a new document, and the stale writers of the deleted one stay refused;
- the copies and entries of other sources on the same target, and the other fields of the target, are never written by the sync of a source;
- `EmbedsMany` and `EmbedsOne` targets, `ObjectId` / string / integer ids (an `ObjectId` and its hexadecimal string name the same source, ids that differ by case are different sources, also under a case-insensitive collation), and tenant databases (`SyncContext`: the same ids in two databases have independent revisions).

Barriers in `tests/Concurrency/StaleWriteTest.php` force each interleaving (the second writer runs to completion inside the `saved` or `retrieved` event of the first one); `tests/Concurrency/StampedWriteRulesTest.php` checks the rule on the raw documents for the pipeline path and the Queryable Encryption path.

## How

- **Source revision.** A source (an `MDModel` with an `EmbedsOne` / `EmbedsMany` relationship that has a target) stores `_sync_revision`: `1` on insert, incremented atomically by every update through the model (`$inc` in the same update, also for a document written before 4.2, which gets `1` with its first update), soft deletes and restores included. Revisions are counters, not clocks.
- **Incarnation.** A source also stores `_sync_epoch`, a random token set on insert and never changed. It is only compared for equality: it tells a document inserted again with the same `_id` from the deleted one.
- **Stamped copies.** Each target write carries the revision and incarnation of the source state it was built from, read in one document read (a single-document read is atomic). The job reads the stored source; the synchronous path uses its own in-memory state only when the stored revision is the one its save wrote (one extra read per `storeWithSync()` / `updateWithSync()` with targets), otherwise it writes the stored state as the job does.
- **Entries on the target.** A target document stores `_sync_refs`, one entry per relationship (`m`, the method on the target) and source (`id`, its `ref_id`): `r` the revision, `e` the incarnation, `s` the state (`1` copy present, `0` removed, `-1` source deleted), `d` the incarnations deleted before (only when there are some). The mini models themselves are unchanged.
- **Conditional write.** A write is applied only when the entry allows it (`SyncStamp::allows()`): no entry (a copy written by 4.1 counts as older than any revision); another incarnation (unless listed as deleted); a present copy at the same or an older revision; a removal at an older revision (or the same revision for a removal). A deletion is always applied. The copy, the entry and `updated_at` are written by one pipeline update per chunk of targets, atomic per document. A removal records its entry on every target it names, with or without a copy (the tombstone that refuses a stale upsert).
- **Deletes.** `destroyWithSync()` now removes the copies after the delete query, from the stored state: a document that no longer exists leaves a deletion (`s: -1`) of its incarnation; a soft-deleted one (still stored, outside its scopes) leaves a removal at the revision of the soft delete, so a restore and the next update write the copies back.

The bookkeeping fields `_sync_epoch` and `_sync_refs` are hidden from `toArray()` / `toJson()` of every `MDModel`; `_sync_revision` stays visible (referenced children use it for optimistic concurrency, see [referenced-relationships.md](../referenced-relationships.md)).

## What is not guaranteed

- **Writes outside the package.** A write that does not go through an `MDModel` update (raw collection writes, `Model::increment()`, mass `Builder::update()`, bulk imports) does not increment `_sync_revision`; its changes reach the targets with the next package write of the source. Copies written by hand, or by `updateRelationWithSync()` / `removeRelationWithSync()` (unstamped, as before), do not update the entries.
- **Concurrent partial updates of different fields.** The synchronous path writes the state of its own instance when its save produced the stored revision; a writer that saved a newer revision writes that revision's state. The final copy is the stored state of the highest revision written by a writer with target sync on; a writer that saved with target sync off (`withoutTargetSync()`, `sync_targets => false`) leaves its changes to the next synced write.
- **A writer of a deleted incarnation that outlives a re-creation it did not see removed.** The deletion is recorded on the targets the document referenced when it was deleted. A stale writer of that incarnation still running after the document was deleted and inserted again can write a target the deleted document had stopped referencing before its deletion (its entry is a removal of that incarnation, then replaced by the new one). This needs a job delayed across a removal, a delete, a re-insert and a sync of the new document.
- **Entries are kept.** `_sync_refs` keeps one small entry per relationship and source that ever wrote the target, removals and deletions included (they are what refuses stale writers). There is no pruning command; an entry can be removed by hand (`$pull` from `_sync_refs`) once no writer older than it can still run (all queues drained), at the price of the protection for that source.
- **Queryable Encryption.** Without update pipelines the conditional write takes several single-document updates per target: the entry is read, claimed by a compare-and-set on its stored value (retried up to 10 times when another writer of the same source changes it in between, then `ConstrainedWriteMissedException`), then the copy is written by steps that each require the claimed entry. A newer writer that claims after us makes our remaining steps match nothing, so the copy converges, but a reader can see the new entry with the old copy between two steps. Under `w=0` on an encrypted collection the writes are not stamped (no conditional multi-step write without acknowledgements).
- **`target_additional_data`.** It is not part of the source revision: two writers of the same revision with different `target_additional_data` keep the copy of the first one, and a queued job still carries the data of its own request.
- **Membership decided by both sides.** For a relationship synced in both directions, a stale writer of one side can still write the other side's list (each side is protected for its own source only).
- **Nested targets** (level > 1) are not synced on the background path, as before.

## Synchronous and background paths

Both paths use the same conditional writes, and the synchronous path falls back to the job's code (`SyncTargetJob::syncStoredSource()`) whenever its own state is not the stored one, and for `destroyWithSync()`. One difference is kept by default: the synchronous path does not remove the source from an `EmbedsOne` target it stops referencing or when it is deleted (3.x behaviour), the job does. Set `clean_embeds_one_targets` to `true` to make the synchronous path remove it too; `tests/Concurrency/SyncQueueParityTest.php` checks that both paths then leave the same raw documents for create, update, move, `null`, delete, repeated delete and SoftDeletes.

## Compatibility

- New fields: `_sync_revision` and `_sync_epoch` on sources, `_sync_refs` on targets. No migration: documents written by 4.1 have none, count as older than any revision and get them with their next write.
- Rollback to 4.1: 4.1 ignores the three fields; `$unset` them if needed. Jobs queued by 4.1 (payload version 2) run unchanged; jobs queued by this version carry the incarnation (payload version 3) and must be drained before a rollback.
- Each `storeWithSync()` / `updateWithSync()` that writes targets synchronously reads the revision of the saved source once.
