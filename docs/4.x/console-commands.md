# Console commands

The service provider (`src/MongoAutoSyncServiceProvider.php`) registers six Artisan commands (sources in `src/Console/`). An uncaught exception makes Artisan exit with code 1.

| Command | Purpose | Writes? |
| --- | --- | --- |
| [`mongo-sync:check-config`](#mongo-synccheck-config) | validate the `$mongoRelation` of every model | no |
| [`mongo-sync:analyse [--fix]`](#mongo-syncanalyse) | find references without a matching back reference | only `--fix` dispatches jobs |
| [`mongo-sync:sync-collection {model}`](#mongo-syncsync-collection) | re-dispatch target sync for every document of a model | dispatches jobs |
| [`mongo-sync:benchmark {model} {count=100} [--force]`](#mongo-syncbenchmark) | time plain MongoDB operations on documents it creates | creates and removes its own documents |
| [`drop:collection {collection_name} [--force]`](#dropcollection) | destroy every document of a model with `destroyWithSync()` | **deletes data** |
| [`model-doc:generate {collection_name}`](#model-docgenerate) | print a PHPDoc block for a model | no |

Model discovery (all commands except `sync-collection` and `benchmark`): the files under `model_path` (recursively, a sub-directory is a sub-namespace of `model_namespace`) and the classes `model_namespace\Ucfirst(key)` of `other_models` ([configuration.md](configuration.md)).

## `mongo-sync:check-config`

```bash
php artisan mongo-sync:check-config
```

No arguments or options. For every discovered class with `getMongoRelation()` it checks each relationship: `type` is one of `EmbedsOne`, `EmbedsMany`, `HasOne`, `HasMany`; `model` is an existing class; with a target (`has-target` not `false`), `modelTarget`, `methodOnTarget` and `modelOnTarget` are present and `modelTarget` exists. It does **not** check: `typeOnTarget`, the referenced keys (`foreignKey`, `localKey`, `onParentDelete`, `clientIds`), whether `methodOnTarget` exists on the target, or whether the relation methods (`tags()`, `books()`) exist and match the declaration. Those are checked when a write runs, so a clean `check-config` does not prove a relationship can be written.

Exit codes: `0` all valid; `1` an invalid relationship, a model that cannot be instantiated, or a missing / unreadable `model_path`. Use it as a CI step.

## `mongo-sync:analyse`

```bash
php artisan mongo-sync:analyse [--fix]
```

For every concrete `MDModel` discovered and every `EmbedsOne` / `EmbedsMany` relationship with a target, it checks that each referenced target exists and embeds the source back in `methodOnTarget`. It prints one line per anomaly (`Target not found: ...`, `Inconsistency: ... but target missing back reference.`, `Conflict: ... which embeds <source> instead; not repaired.`) and ends with `Analysis finished: <n> anomalies, <n> errors, <n> repair jobs dispatched.`

| Option | Effect |
| --- | --- |
| none | read only: nothing is written, no job is dispatched |
| `--fix` | dispatches at most one `SyncTargetJob` per source document and relation with a missing back reference, on `queue_connection` / `queue_name`. Missing targets are never recreated; an `EmbedsOne` inverse that already embeds another document is a conflict, not repaired. |

Exit codes: `0` no anomaly and no error; `1` otherwise, **also with `--fix`** (a dispatched repair is not a clean scan: run the command again after the worker). `HasOne` / `HasMany` relations with a target are reported as unsupported (code 1).

It reads the sources with a cursor, in pages of up to 100 documents or 1000 references, and their targets in chunks of 250 ids (only `_id` and the back-reference field). Targets whose query cannot be batched safely are read one reference at a time, with a `Per-reference reads for <target>: <reason>.` line (not an anomaly). It is not a consistent snapshot, it does not compare the copied values, and it does not look for orphan copies on the target side. Details of 4.1 batching: [UPGRADE-4.1.md](../../UPGRADE-4.1.md#7-console-commands).

## `mongo-sync:sync-collection`

```bash
php artisan mongo-sync:sync-collection "App\Models\Post"
```

| Argument | Meaning |
| --- | --- |
| `model` | the fully qualified class name of an instantiable Eloquent model |

Reads every document of the model in chunks of 100 and, for each relationship with a target, dispatches `SyncTargetJob::dispatchFor($document, $method, $relation, <current references>, [])` on `queue_connection` / `queue_name`, **whatever `use_background_sync` says**. Current behaviour, to know before running it:

- each job only adds or rewrites (upserts) the copy of the document on the targets it currently references; it removes nothing, so copies left on targets the document no longer references stay (find them with `mongo-sync:analyse`);
- a relationship counts as "with a target" unless it declares `'has-target' => false`, so a `HasOne` / `HasMany` relationship that omits that key also gets a job, and that job fails in the worker because the relationship has no `modelTarget`: declare `'has-target' => false` on referenced relationships, as [referenced-relationships.md](referenced-relationships.md#declaration) shows;
- a worker must run (or the queue driver must be `sync`), even in synchronous mode.

Exit codes: `0` after dispatching; `1` when the class does not exist or is not an instantiable Eloquent model (checked before anything is read).

## `mongo-sync:benchmark`

```bash
php artisan mongo-sync:benchmark "App\Models\Post" 100
```

| Argument / option | Meaning |
| --- | --- |
| `model` | fully qualified class name of an Eloquent model stored in MongoDB and keyed by `_id` (`id` / `_id`) |
| `count` | number of documents, default `100`, at least `1` |
| `--force` | run outside the `local` and `testing` environments |

**What it measures**: the time (ms, total and average per document) of plain model operations on `count` **empty** documents it creates: `Insert` (`new $model` + `save()`, one per document), `Read` (queries by exact `_id`, one per chunk of 250 ids), `Update` (`touch()`, one per document) and `Delete` (`delete()`, one per document). It does **not** call `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` and writes no relationship, so it does **not** measure the cost of target sync. For a comparison of sync costs see [BENCHMARK.md](../../BENCHMARK.md); for the cost model see [performance.md](performance.md).

**Safety rules** (`src/Console/BenchmarkCommand.php`):

- runs only in `local` / `testing` unless `--force` is passed;
- refuses, before writing, a class that does not exist, is not an Eloquent model, is not stored on a MongoDB connection, or whose key is not the document `_id`;
- identifies its documents by the exact `_id` of its own successful insert commands (the physical collection, with the connection's `prefix`): existing documents and documents inserted by model listeners are never read, changed or removed;
- reads with the model's query (global scopes included) plus that `_id`; the update and delete of an `MDModel` are pinned to it;
- removes its documents at the end by exact `_id`, also when an operation fails, physically (trashed `SoftDeletes` documents included), inside the active transaction's session if there is one;
- if it cannot record the `_id` of every saved document, it reports no benchmark, names the collection where the unidentified documents are left, and exits with `1`.

Exit codes: `0` benchmark reported; `1` refused or failed as above.

## `drop:collection`

```bash
php artisan drop:collection Post [--force]
```

| Argument / option | Meaning |
| --- | --- |
| `collection_name` | despite its name, the **model class base name** (case-insensitive file name match under `model_path`, then the keys of `other_models`), not the MongoDB collection name |
| `--force` | run outside the `local` and `testing` environments |

Calls `destroyWithSync()` on every document of the model, one by one, so targets and referenced children are cleaned as by a normal delete. Without `--force` outside `local` / `testing` it exits with `1` before resolving the model or reading any document. Exit codes: `0` done (also for an empty collection); `1` refused; an unknown model throws `ModelNotFoundException` (exit code 1).

## `model-doc:generate`

```bash
php artisan model-doc:generate Post
```

| Argument | Meaning |
| --- | --- |
| `collection_name` | the model class base name, looked up as for `drop:collection` |

Prints a PHPDoc block (`@property` lines for `id`, each item, `array` for `is-ml` items, and each relationship typed by its `model` class) to paste into the model for IDE autocompletion. It writes nothing. An unknown model throws `ModelNotFoundException`; an unreadable `model_path` throws `InvalidConfigurationException`.
