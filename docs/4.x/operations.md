# Operations runbook: growth limits, analyse and repair, exit codes

What to configure and run to keep the denormalized copies of `offline-agency/laravel-mongo-auto-sync` bounded and consistent in production. Everything below is in the Unreleased version after 4.1.0 (see [CHANGELOG](../../CHANGELOG.md#unreleased)); every option is opt-in and the defaults keep the 4.1 behaviour.

## Growth limits

A source copied on many targets, or a target that collects the copies of many sources, grows without bound: a relationship payload can name any number of targets, and an `EmbedsMany` copy list grows with every source. MongoDB rejects a document over 16 MiB (16777216 bytes) with a driver error. The `limits` configuration rejects such writes before they start, with an explicit error instead of a driver error halfway through the write. A limit never truncates a payload or a list.

<!-- docs-check:skip-php -->
```php
// config/laravel-mongo-auto-sync.php
'limits' => [
    'max_relationship_items' => 500,          // documents in one relationship payload
    'max_targets_per_write' => 1000,          // targets that receive the copy of a source, per relationship and write
    'max_embedded_copies' => 5000,            // copies in a target's EmbedsMany list after the write
    'max_target_document_bytes' => 15728640,  // estimated target size after the write: 15 MiB keeps a 1 MiB margin
],
```

| Limit | Counts | Checked |
| --- | --- | --- |
| `max_relationship_items` | the documents of one relationship payload of `storeWithSync()` / `updateWithSync()`, for every relationship type and for nested embedded payloads (`<method>-<nested>`). Duplicates count. | while the request is validated, before the document is saved |
| `max_targets_per_write` | the distinct targets that receive the copy of the source for one relationship (duplicate ids count once). A relationship the request omits and whose targets are refreshed counts its stored targets. Removals (targets the source leaves) are not counted: they only shrink the targets. Not applied when the operation does not sync its targets (`sync_targets => false`, `withoutTargetSync()`). | sync path: before the document is saved. Background path: in `SyncTargetJob`, before its first write |
| `max_embedded_copies` | the copies in the `EmbedsMany` list of each target once the copy is written: the copies of other sources plus one (a source that is already on the target replaces its own copies). | before the document is saved (one aggregate per chunk of target ids, only when configured); in `SyncTargetJob` before its first write |
| `max_target_document_bytes` | the estimated BSON size of each target once the copy is written: the stored size, minus the copies the write replaces, plus the new copy and a fixed slack of 64 bytes plus the length of the field name (the estimate errs on the high side). | as `max_embedded_copies` |

`null` (the default) means unlimited and reads nothing. A value must be a positive integer (a numeric string, as an environment variable gives it, is accepted); anything else throws `InvalidConfigurationException` on the first synchronised write.

What a rejected write looks like:

- Synchronous path: `storeWithSync()` / `updateWithSync()` throw `OfflineAgency\MongoAutoSync\Exceptions\SyncLimitExceededException`, a subclass of `InvalidRequestException` (map it to HTTP 422 like the other request errors). Nothing was written: neither the document, nor a target, nor a referenced child. `$e->limit`, `$e->maximum` and `$e->actual` carry the limit name and the counts; the message names the relationship, the model classes and the counts, never an id or a stored value.
- Background path (`use_background_sync`): `SyncTargetJob` throws the same exception before its first write, so the job fails with that message and the queue's `tries` / `failed_jobs` apply. The source document is already saved (the job runs after the save): the targets keep their previous copies. Raise the limit or reduce the fan-out, then retry the failed job or run `mongo-sync:sync-collection`.
- The two target limits are a preflight, not a lock: a concurrent writer can still grow a target between the check and the write. The copy and size checks of an embedded document that has relationships of its own run before that document's own save.

Without a limit, a write that would grow a target past 16 MiB fails on the server (`Resulting document after update is larger than 16777216`): the driver exception reaches the caller, nothing is reported as a success. Without `'transaction' => true` the source document saved before the target write stays saved and the target is not changed. Target writes are chunked (up to 250 ids or 512 KiB of ids per update) and an update of many documents is not atomic: when one target of a chunk is too large, other targets of the chunk, and the targets of earlier chunks, may already hold the new copy. Only `'transaction' => true` (replica set or sharded cluster) makes the whole write all or nothing.

## Analyse and repair

`mongo-sync:analyse` reads the sources of every relationship with a target (or only the given ones) and checks their copies on the targets. It writes nothing unless `--fix` is given, and with `--dry-run` it writes nothing even then.

| Check | Default | With `--deep` |
| --- | --- | --- |
| Target not found (the source links to a target that does not exist) | yes | yes |
| Missing copy (the target does not embed the source back) | yes | yes |
| Conflict (an `EmbedsOne` target embeds another source) | yes | yes |
| Stale copy (a field of the copy differs from the mini model the stored source builds; fields the source does not store, which come from `target_additional_data`, are not compared) | no | yes |
| Duplicate copies (an `EmbedsMany` target holds the source more than once) | no | yes |
| Orphan copy (a target holds a copy of a source that does not exist, or that does not link to it); the copies of every model that writes the same target list are accepted, so a model that cannot be read makes the orphan scan of that list fail with an error | no | yes |

Options:

| Option | Effect |
| --- | --- |
| `--fix` | dispatches one `SyncTargetJob` per source document and relation (on `queue_connection` / `queue_name`) that rewrites the copy of the source on its targets with a missing, stale or duplicate copy (the stored source is authoritative; deleted targets are never recreated). Behaviour of 4.1 for missing copies, unchanged. |
| `--remove-orphans` | with `--deep --fix`, also dispatches the jobs that remove orphan copies (each job reloads the source and removes the copy only from the targets the source does not link to). Without it, orphans are only reported. |
| `--dry-run` | lists the jobs `--fix` (and `--remove-orphans`) would dispatch, with their source, relation and target ids (`Would dispatch a repair job that rewrites the copy of <source> <id> (<relation>) on <target> <ids>.`), and dispatches nothing. |
| `--deep` | adds the stale, duplicate and orphan checks (an extra scan of each target collection a relation writes). |
| `--model=<class>` | analyses only these source models (repeatable). Discovery is skipped; the orphan scan still considers every discovered model that writes the same target list. |
| `--ids=<id,id>` | with `--model`, only these source ids (a numeric id also names the integer key); the orphan scan only looks at the copies of these ids. |
| `--limit=<n>` | reads at most `n` source documents per relation (and `n` target documents per orphan scan); the scan is then reported as incomplete. |
| `--format=json` | prints one JSON document instead of the text lines. |

The JSON document holds ids, counts and model, relation and field names only: no stored value and no exception message (errors carry their type and exception class).

```json
{
    "status": "anomalies",
    "exit_code": 1,
    "complete": true,
    "options": {"fix": false, "dry_run": false, "deep": true, "remove_orphans": false, "models": ["App\\Models\\Article"], "ids": null, "limit": null},
    "counts": {"sources": 120, "references": 340, "targets": 80, "anomalies": 1, "errors": 0, "repairs_planned": 0, "repairs_dispatched": 0, "findings": {"stale": 1}},
    "findings": [
        {"type": "stale", "source_model": "App\\Models\\Article", "relation": "categories", "source_id": "6650…", "target_model": "App\\Models\\Category", "target_id": "6651…", "fields": ["title"]}
    ],
    "repairs": [],
    "errors": []
}
```

Finding types: `missing_target`, `missing_copy`, `conflict`, `stale`, `duplicate` (with `copies`), `orphan` (with `source_exists`). Repair actions: `sync` (rewrite the copy on `target_ids`) and `remove` (remove the copy from `target_ids`), with `dispatched: false` in a dry run.

A typical repair:

1. `php artisan mongo-sync:analyse --deep --format=json > analyse.json` (read only).
2. `php artisan mongo-sync:analyse --deep --fix --remove-orphans --dry-run` and review the planned jobs.
3. `php artisan mongo-sync:analyse --deep --fix [--remove-orphans]`, then let the queue worker run the jobs.
4. Run step 1 again: exit code `0` confirms the repair (the run that dispatched the jobs still exits `1`).

The scan is not a consistent snapshot: run it when writes are quiet, or expect findings that a running sync is about to fix.

`mongo-sync:sync-collection {model} --dry-run` counts the jobs the command would dispatch (one per document and relation with a target) and dispatches nothing. `mongo-sync:check-config` only reads the model configuration.

## Exit codes

| Command | 0 | 1 | 2 | 3 |
| --- | --- | --- | --- | --- |
| `mongo-sync:analyse` | complete scan, no anomaly, no error | anomalies or errors (also after `--fix` dispatched jobs, and with `--dry-run`) | invalid option or scope (`--format`, `--limit`, `--model`, `--ids`, `--remove-orphans` without `--deep`): nothing is read | scan stopped by `--limit` without anomaly or error (incomplete) |
| `mongo-sync:sync-collection` | jobs dispatched (or counted with `--dry-run`) | unknown or non-model class | | |
| `mongo-sync:check-config` | no configuration error | configuration errors | | |
| `mongo-sync:benchmark` | report printed | refused (environment, class, key, `--payload`) or documents that could not be identified | | |

`mongo-sync:benchmark` is a CRUD diagnostic, not a comparative benchmark: see [BENCHMARK.md](../../BENCHMARK.md).
