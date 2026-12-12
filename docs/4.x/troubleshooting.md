# Troubleshooting

Start with two commands: `php artisan mongo-sync:check-config` (configuration) and `php artisan mongo-sync:analyse` (data). Set `MONGO_AUTO_SYNC_LOGGING=true` to log every `storeWithSync` / `updateWithSync` call at `debug` level.

## The targets are not updated

| Check | Fix |
| --- | --- |
| The write used `save()` / `update()` / a raw query, not a `*WithSync` method | In synchronous mode only `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` sync targets. |
| `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` and no worker runs, or it listens on another connection / queue | Run `php artisan queue:work <queue_connection> --queue=<queue_name>` ([queue-workers.md](queue-workers.md)); look at `failed_jobs`. With `MONGO_AUTO_SYNC_QUEUE_NAME` unset the jobs go to the connection's default queue, not to a queue named after the package. |
| The relationship has `'has-target' => false`, or lacks `modelTarget` / `methodOnTarget` / `modelOnTarget` | `mongo-sync:check-config`. |
| The call ran with `['sync_targets' => false]`, `withoutTargetSync()` or `destroyWithSync(false)` | Intended: re-sync with `mongo-sync:sync-collection`. |
| The target is outside its model's global scopes (another tenant, soft-deleted) | Intended: such targets are never written. |
| The `ref_id` names no document (wrong id, or a string vs integer id) | The package never creates targets; integer `123` and string `"123"` are different ids. |
| The inverse is `EmbedsOne` and the source was removed by a synchronous `updateWithSync()` / `destroyWithSync()` | Known 3.x behaviour: use background sync, or clear it yourself ([known-limitations.md](known-limitations.md)). |
| The document you look at is a target of a target (level 2) | Nested targets are not synchronised. |
| Background mode: only `target_additional_data` changed | No job is dispatched until a field or a reference of the source changes. |

## The target holds an old value

- Background mode: the job has not run yet (eventual consistency), or two jobs of the same source ran concurrently and the older copy won. Re-sync: `mongo-sync:sync-collection`.
- A non-editable field (`is-editable => false`) is copied from the stored source, not from the request.
- `target_additional_data` overrides the copied value: check what your call passes for `modelOnTarget`.
- An `EmbedsOne` inverse still shows a source deleted or unlinked on the synchronous path (known limitation).

Find the stale or missing copies with `php artisan mongo-sync:analyse` (read only), then repair the missing back references with `mongo-sync:analyse --fix` (it queues the jobs: a worker must run) or rewrite every copy of a model with `mongo-sync:sync-collection` ([console-commands.md](console-commands.md)). `analyse` does not compare copied values, so a copy with an old value is repaired by `sync-collection` or by the next `updateWithSync()` of its source.

## Exceptions on write

| Message | Cause and fix |
| --- | --- |
| `Missing relationship '<method>' in the request.` | Full requests need every relationship key: send `null` / `""` / `"[]"`, use `['request_type' => 'partial']`, or set `missing_relationships` to `keep` ([embedded-relationships.md](embedded-relationships.md#full-and-partial-requests)). |
| `Error - '<key>' attribute not found in the request.` | A full request misses an item, or a nested relationship key `<method>-<nested>-<index>`. |
| `Error - <key> attribute not found in relationship '<method>' of <class>.` | Each object of a relationship payload must hold every item of the mini model, `ref_id` included. |
| `Invalid payload for relationship '<method>': expected a JSON string ...` | The relationship was sent as a PHP array or a JSON body object instead of a JSON **string**. Encode it: `json_encode([...])`. |
| `Invalid JSON in relationship ...` | The string is not JSON; `"0"` and `"false"` are rejected since 4.0. |
| `modelOnTarget not found on relationship <method> ...` | A relationship with a target (the default) needs `modelOnTarget`; referenced relationships need `'has-target' => false`. |
| `The query of '<target>' cannot filter a write ...` | A global scope of the target model uses `groupBy` / aggregation: remove it from the target model. |
| `A target of '<method>' (<class>) no longer matches its global scopes ...` | `ConstrainedWriteMissedException`: the target left its scope during the sync. Retry; use `'transaction' => true` to keep the source and targets atomic. |
| `Transaction numbers are only allowed on a replica set member or mongos` (server error) | `'transaction' => true` needs a replica set ([transactions.md](transactions.md)). |

All exception classes: [error-handling.md](error-handling.md).

## Jobs fail

- `SyncContextException`: the connection of the job now points to another database, or a tenant cannot be resolved. Fix the connection or the `context_resolver`; nothing was written ([multi-tenancy.md](multi-tenancy.md)).
- Jobs queued by another version: drain the queue before upgrading.
- After a deploy workers run old code until `php artisan queue:restart`.

## Installation and setup

- `composer install` fails on `ext-mongodb`: 4.1 needs `ext-mongodb` 2.5.10 or later ([installation.md](installation.md)).
- A model reads or writes the wrong collection: 4.x reads the collection name from `$table`, not `$collection`.
- `Model not found` from `drop:collection` / `model-doc:generate`: the argument is the model class base name, looked up under `model_path` / `model_namespace` and `other_models` ([configuration.md](configuration.md)).
- Batched target reads fall back to one read per id: grant the `listCollections` privilege, and keep target global scopes to plain filters ([performance.md](performance.md#per-id-fallback)).
- After recreating a target collection with another default collation, restart the workers (`queue:restart`) or call `IdBatch::flushCollations()`.

## Still stuck

Collect the output of `mongo-sync:check-config` and `mongo-sync:analyse`, the versions (`composer show offline-agency/laravel-mongo-auto-sync mongodb/laravel-mongodb laravel/framework`, `php --ri mongodb`) and the MongoDB server version and topology, then open an issue. Report security problems privately: [security.md](security.md).
