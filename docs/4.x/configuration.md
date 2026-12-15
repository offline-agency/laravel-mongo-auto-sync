# Configuration

The configuration lives in `config/laravel-mongo-auto-sync.php` (source: `config/laravel-mongo-auto-sync.php`). Publish it with:

```bash
php artisan vendor:publish --provider="OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider" --tag="config"
```

## Keys

| Key | Env variable | Default | Used by |
| --- | --- | --- | --- |
| `model_path` | | `app_path().'/Models'` | Console commands: the directory scanned (recursively) for models. |
| `model_namespace` | | `'App\Models'` | Console commands: the namespace of `model_path`; a sub-directory maps to a sub-namespace (PSR-4). |
| `other_models` | | `['user' => ['model_path' => app_path(), 'model_namespace' => 'App']]` | Console commands: extra models outside `model_path`. The key is the class base name in lower case, the class is `model_namespace\Ucfirst(key)` (here `App\User`). Only `model_namespace` is read: the `model_path` of an entry is not read by any command (kept for compatibility; do not rely on it). A missing class is skipped. |
| `use_background_sync` | `MONGO_AUTO_SYNC_BACKGROUND_SYNC` | `false` | `false`: targets are written inside the `*WithSync` call. `true`: a queued `SyncTargetJob` writes them; a worker is required. See [sync-modes.md](sync-modes.md). |
| `queue_connection` | `MONGO_AUTO_SYNC_QUEUE_CONNECTION` | `null` | Queue connection of `SyncTargetJob` (`null` or `''`: the application default). |
| `queue_name` | `MONGO_AUTO_SYNC_QUEUE_NAME` | `null` | Queue name of `SyncTargetJob` (`null` or `''`: the connection's default queue). |
| `logging` | `MONGO_AUTO_SYNC_LOGGING` | `false` | Log `storeWithSync started ...` / `updateWithSync started ...` at `debug` level. |
| `missing_relationships` | `MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS` | `'throw'` | What a **full** request without a relationship key does: `'throw'` raises `InvalidRequestException` before anything is written; `'keep'` keeps the stored relationship and refreshes its targets, as a partial request does. Any other value: `InvalidConfigurationException`. See [embedded-relationships.md](embedded-relationships.md#full-and-partial-requests). |
| `context_resolver` | | `null` | `null`, or the class name of an implementation of `OfflineAgency\MongoAutoSync\Context\SyncContextResolver`, for tenant databases selected at runtime. See [multi-tenancy.md](multi-tenancy.md). |
| `durable_sync` (Unreleased) | `MONGO_AUTO_SYNC_DURABLE_SYNC` | `false` | Background sync only. `'outbox'`: one outbox intent per relationship, committed in the transaction of the source write (replica set; a standalone server is refused with `DurableSyncException`); `'outbox_best_effort'`: the same without atomicity. The intents are applied by `mongo-sync:outbox`. See [durable-sync.md](durable-sync.md). |
| `outbox` (Unreleased) | `MONGO_AUTO_SYNC_OUTBOX_COLLECTION` (`collection`) | `collection` `'mongo_sync_outbox'`, `max_attempts` `5`, `backoff_seconds` `10`, `max_backoff_seconds` `3600`, `lease_seconds` `60`, `retention_days` `7` | `mongo-sync:outbox`: the intents collection, retries with exponential backoff before a dead letter, the claim lease, how long applied intents are kept. See [durable-sync.md](durable-sync.md). |
| `limits` (Unreleased) | | `max_relationship_items`, `max_targets_per_write`, `max_embedded_copies`, `max_target_document_bytes`: all `null` (unlimited) | Opt-in growth limits checked before the first write; a write over a limit throws `SyncLimitExceededException` (the background job fails). See [operations.md](operations.md#growth-limits). |
| `change_streams` (Unreleased) | | `models` `[]`, `state_collection` `'mongo_sync_stream_state'`, `failed_collection` `'mongo_sync_stream_failures'`, `on_failure` `'stop'`, `event_attempts` `3`, `lease_seconds` `30`, `reconnect_attempts` `10`, `backoff_ms` `500`, `max_backoff_ms` `30000`, `max_await_ms` `1000`, `check_pre_images` `true`, `log_channel` `null`, `log_level` `'warning'` | `mongo-sync:watch`: the allowlist of source models, where resume tokens, leases and dead-lettered events are stored, what a failing event does, the lease, retries and backoff, the pre-image check and logging. See [change-streams.md](change-streams.md). |
| `nested_targets` (Unreleased, experimental) | `MONGO_AUTO_SYNC_NESTED_TARGETS` (`enabled`) | `enabled` `false`, `max_depth` `3`, `max_targets` `500` | Declared copies inside the embedded documents of a target (`nestedTargets` of a relationship): the flag, the deepest path, the fan-out budget per write. See [nested-targets.md](nested-targets.md). |

`queue_connection` and `queue_name` are read when a job is dispatched (`SyncTargetJob::dispatchFor()` in `src/Jobs/SyncTargetJob.php`); `use_background_sync` is read at every write; the console keys are read when a command runs.

## Example `.env`

```dotenv
MONGO_AUTO_SYNC_BACKGROUND_SYNC=true
MONGO_AUTO_SYNC_QUEUE_CONNECTION=redis
MONGO_AUTO_SYNC_QUEUE_NAME=mongo_auto_sync
MONGO_AUTO_SYNC_LOGGING=false
MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS=throw
```

Run the worker on the same connection and queue: `php artisan queue:work redis --queue=mongo_auto_sync` ([queue-workers.md](queue-workers.md)).

## Not configuration keys

These are per-call options of the sync methods, not config keys (see [api-reference.md](api-reference.md#options-of-the-sync-methods)):

- partial requests: `['request_type' => 'partial']`;
- disabling target sync for one call: `['sync_targets' => false]`, `destroyWithSync(false)`, `withoutTargetSync()`;
- transactions: `['transaction' => true]`.

The `fb_id` key of 3.x was removed in 4.0; a published file that still contains it keeps working (the key is ignored).
