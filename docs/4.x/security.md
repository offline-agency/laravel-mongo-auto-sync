# Security and data integrity in laravel-mongo-auto-sync 4.x

This page is for applications that use `offline-agency/laravel-mongo-auto-sync` 4.x: what the package protects against, what it leaves to you, and how to run it safely. It describes 4.1.0; every guarantee below points to the code or to a test of this repository.

Related pages: [consistency](consistency.md), [transactions](transactions.md), [queue workers](queue-workers.md), [known limitations](known-limitations.md), [console commands](console-commands.md), [tenancy](../tenancy.md), [referenced relationships](../referenced-relationships.md), [roadmap](../compatibility/roadmap.md), [CHANGELOG: Known issues](../../CHANGELOG.md#known-issues).

## Threat model

The package sits between your controllers and MongoDB. It assumes:

| Actor | Trusted? | What it controls |
| --- | --- | --- |
| End user / API client | **No** | the HTTP request: item values, relationship payloads (JSON strings), ids |
| Your application code | Yes | which `Request` reaches `storeWithSync()` / `updateWithSync()`, `$additionalData`, `$options`, `target_additional_data`, model configuration, global scopes, the `context_resolver` |
| Queue store and workers | Yes | `SyncTargetJob` payloads; whoever can write the queue can make a worker sync any source |
| Operators (console) | Yes | `drop:collection`, `mongo-sync:analyse --fix`, `mongo-sync:benchmark`, `mongo-sync:sync-collection` |
| MongoDB deployment | Yes | standalone, replica set or sharded cluster; credentials are never serialised by the package |

The package is **not** an authorization layer and **not** a validation layer for your fields. It validates the structure of what it writes (ids, relationship payloads, ownership of referenced children) so that a malformed or hostile payload cannot make *the package* write outside the documents it is asked to write.

## What the package guarantees

### Input structure (validated before the first write)

- **Only declared items are written on the source.** `fillAllItems()` copies the keys of `$items` only (`src/Traits/PlainMongoTrait.php`); other request keys (`is_admin`, `role`, `_id`, `id`) are ignored and the key of a new document is never taken from the request (`tests/Security/PayloadInjectionTest.php`).
- **Only the mini model's items are stored from an embedded payload document**; extra keys are dropped (`processEmbedOnCurrentCollection()`, `tests/Security/PayloadInjectionTest.php`).
- **Relationship payloads** must be a JSON string holding objects or `null`; invalid JSON, scalars, operator ids (`{"$ne": null}`), objects or lists as `ref_id` are rejected with `InvalidRequestException` before anything is written (`SyncHelper::assertSafeRefIds()`, `tests/Compatibility/SafeRefIdsTest.php`, `tests/Compatibility/ReviewFindingsTest.php`, `tests/Compatibility/UntrustedIdTest.php`).
- **Full requests** must contain every top-level relationship key (#55, `missing_relationships = throw` by default), every embedded document must carry all mini-model fields, and dates must parse, before the first write (`validateRelationshipRequest()`, `tests/RelationshipRequestValidationTest.php`, `tests/Regression/EmbeddedItemValidationTest.php`).
- **Error messages do not contain request values** (`tests/Compatibility/ReviewFindingsTest.php`).

### Referenced relationships (`HasOne` / `HasMany`, #46)

- A child is identified only among the children the parent holds through its declared relation (conditions, local key, window, global scopes). Another parent's child and an unknown id get the same `Referenced document not found` error: no take-over and no existence oracle (`ReferencedWritePlanner::plan()`, `tests/Referenced/OwnershipTest.php`).
- Child payloads may write only the child's `$items` and relationship keys; the foreign key is never writable (`writableFields()`).
- Every child update and delete filters on ownership at write time: a child moved to another parent meanwhile is not written (`ReferencedConflictException`), and optimistic revisions (`_sync_revision`) are honoured when the client sends them (`tests/Referenced/AuditTest.php`, `tests/Referenced/WriteGuaranteesTest.php`).
- With `'clientIds' => true` a retried create is idempotent; the trade-off is documented: the "id already in use" answer reveals whether an id exists ([referenced-relationships.md](../referenced-relationships.md)).

### Target writes and tenants

- Target documents are looked up through their model's query, **global scopes included**, and every write filters by the stored `_id` of the selected target plus those scopes; a target that leaves the scope between read and write raises `ConstrainedWriteMissedException` instead of being written (`TargetWriter`, `tests/WritesTargetScopeTest.php`).
- Target writes are atomic per command (`$pull` / `$set` / one pipeline update), so different sources writing the same target do not lose each other's copies (`tests/TargetSyncTest.php`).
- A source on another connection or tenant database is synced in that database. A queued job carries logical identifiers only (connection name, database name, tenant id; never host, DSN or credentials) and refuses to run if the connection now points to another database or the tenant cannot be resolved, without writing anything (`SyncContext::run()`, `tests/Context/SyncContextTest.php`, [tenancy.md](../tenancy.md)).

### Background jobs

- `SyncTargetJob` carries ids, the four relation keys it reads, the context and only the `target_additional_data` values of the mini model's items: no request input, no model instances (`SyncTargetJob::dispatchFor()`, `tests/BackgroundSyncTest.php`, `tests/WritesJobPayloadTest.php`, `tests/Security/PayloadInjectionTest.php`).
- The job reloads the stored source and trusts it over its payload: running it twice gives the same result and a stale job never re-adds a reference removed meanwhile (`tests/TargetSyncTest.php`, `tests/DispatchCoalescingTest.php`). `queue:retry` of a failed job is safe.
- Jobs dispatched inside a transaction are queued at commit and dropped on rollback (`ShouldQueueAfterCommit`, `tests/Regression/SyncJobAfterCommitTest.php`).

### Logging

`logging` (`MONGO_AUTO_SYNC_LOGGING`, default `false`) logs at `debug` level two messages: `storeWithSync started for model: <class>` and `updateWithSync started for model: <class> with ID: <key>`. No request value, payload, password or token is logged (`MainMongoTrait::logSyncDebug()`, `tests/LoggingTest.php`, `tests/Security/PayloadInjectionTest.php`). The document key is logged: treat it as an identifier subject to your log retention policy.

### Console commands

- `drop:collection` and `mongo-sync:benchmark` run only in the `local` and `testing` environments unless `--force` is passed, and exit with code 1 before reading anything otherwise (`tests/Console/ConsoleDropCollectionGuardTest.php`, `tests/Console/BenchmarkCommandTest.php`).
- `mongo-sync:benchmark` reads, updates and deletes only the documents it inserted, identified by the exact `_id` of its successful inserts; it never touches existing documents, documents inserted by your observers, or other tenants' documents with the same key, and removes its own documents (trashed ones included) in a `finally` block (`tests/Console/ConsoleBenchmark*Test.php`).
- `mongo-sync:analyse` writes nothing without `--fix`; with `--fix` it dispatches at most one job per source and relation, never recreates a deleted target and never overwrites an `EmbedsOne` inverse that embeds another document (`tests/Console/AnalyseRepairClaimTest.php`).

## What the package does not guarantee

Read these before exposing `storeWithSync()` / `updateWithSync()` to untrusted clients.

| Limit | Consequence | What to do |
| --- | --- | --- |
| **Field values are not validated.** Any JSON type (string, number, array, object) reaches an item; the package checks only dates and `is-array` items. | Type confusion, oversized strings, nested documents in your fields. | Validate every item with Laravel validation before the call. |
| **Relationship payloads are trusted for content.** The copy of a target stored on the source (`post.tags[].name`) is the value the client sent, not read from the target. | A client can store a forged name/price in its own copy. | Rebuild relationship payloads server-side from the ids the client chose (read the targets, then encode the mini model yourself). |
| **`ref_id`s are not authorized.** A `ref_id` that does not exist, or whose target is outside the target's global scopes (another tenant), is kept on the source; only the target write is skipped, silently. Any target the scope allows can be linked, and linking an `EmbedsOne` inverse replaces the source it held (last writer wins). | Dangling or cross-tenant ids stored in a tenant's documents; a user can attach its document to (or detach another document from the `EmbedsOne` inverse of) any target it can name. | Check that every `ref_id` exists and that the user may link to it before the call (e.g. `Rule::exists(...)->where('tenant_id', ...)` on the decoded ids). |
| **Tenant scopes must work in queue workers.** A job evaluates the target's global scopes in the worker. A scope that reads request or auth state is empty there and filters nothing. | With background sync, `mongo-sync:analyse --fix` or `mongo-sync:sync-collection`, a copy can be written on another tenant's target. | Configure a `context_resolver` whose `current()` returns the tenant of every tenant-scoped source and whose `run()` sets the state your scopes read, or make the scope fail closed when no tenant is set ([tenancy.md](../tenancy.md)). |
| **Concurrent writes of the same source are not ordered** (roadmap B). | An older mini model can stay on a target. | Use `'transaction' => true` for request-path writes that must be consistent; run `mongo-sync:analyse` periodically ([consistency.md](consistency.md)). |
| **No durable outbox.** Coalesced dispatch lives in memory; a process crash after the source write loses the owed job. | Targets stay stale until the next write of the source. | Run `mongo-sync:analyse` after incidents; repair with `--fix` or `mongo-sync:sync-collection` ([queue-workers.md](queue-workers.md)). |
| **No growth limits** (roadmap G). No cap on the number of documents in a payload, on fan-out (targets per source) or on the size of a target's embedded list. A target near the 16 MB BSON limit fails with a driver error. | A large payload or a popular target (a tag embedding every post) degrades writes and can make them fail. | Cap list sizes in validation (`array|max:N` on the decoded payload); avoid `EmbedsMany` inverses on unbounded targets; monitor document sizes. |
| **Synchronous deletes leave `EmbedsOne` inverses** (`destroyWithSync()` and `updateWithSync()` on the synchronous path, 3.x behaviour). | A deleted or unlinked source can still be shown from an `EmbedsOne` copy. | Use background sync for those relations, or clean them in your own code; `mongo-sync:analyse` reports them. |
| **Transactions cover one connection** and need a replica set or sharded cluster. | Targets or children on another connection are written independently. | See [transactions.md](transactions.md). |
| **Nested targets (level > 1) are not synchronised.** | Copies of copies go stale. | Re-save the intermediate document. |

The full list, with workarounds, is in [known-limitations.md](known-limitations.md) and in the [CHANGELOG Known issues](../../CHANGELOG.md#known-issues); proposals are tracked in the [roadmap](../compatibility/roadmap.md).

## Operational recommendations

### Validate before you sync

Never pass the raw `$request` of an untrusted client. Build the `Request` from validated data that contains **only** the model's items and relationship keys:

```php
use Illuminate\Http\Request;

$data = $request->validate([
    'title' => ['required', 'string', 'max:200'],
    'body'  => ['required', 'string', 'max:20000'],
    'tags'  => ['present', 'nullable', 'json'],
]);

// decode the relationship, check the ids, and rebuild the mini models from the stored targets
$ids = collect(json_decode($data['tags'] ?? '[]', true) ?: [])->pluck('ref_id')->filter()->unique();
abort_if($ids->count() > 50, 422);
$tags = Tag::whereIn('_id', $ids->all())->get();          // the Tag global scopes (tenant) apply
abort_if($tags->count() !== $ids->count(), 422);
$this->authorize('attach', [Post::class, $tags]);

$data['tags'] = $tags->map(fn (Tag $tag) => ['ref_id' => $tag->id, 'name' => $tag->name, 'slug' => $tag->slug])->toJson();

$post = (new Post)->storeWithSync(new Request($data));
```

- Keep `missing_relationships = throw` (default) unless your forms post partial data on purpose (#55).
- `$additionalData` and `target_additional_data` are application data: never fill them from request input. `target_additional_data` overrides the values copied to the targets (including `ref_id` through `_id`).
- Prefer `'request_type' => 'partial'` only for endpoints that genuinely edit a subset of fields; it is not a security boundary.

### Queue workers

- Run a dedicated worker on `queue_connection` / `queue_name`, with the same configuration as the web tier (connections, `context_resolver`): `php artisan queue:work <connection> --queue=<queue_name> --tries=3 --backoff=5,30,120`.
- Monitor `failed_jobs`. `SyncContextException` means the connection points to another database or the tenant cannot be resolved: fix the configuration, then `queue:retry`. Retrying is safe because the job is idempotent.
- `php artisan queue:restart` after every deploy, after changing a target collection's default collation, and before enabling a `context_resolver`; drain the queue with the previous release before upgrading ([tenancy.md](../tenancy.md#payload-versions-and-upgrading)).
- Job payloads contain source and target ids, connection/database/tenant names and `target_additional_data` values. Protect the queue store like the database (authentication, TLS, encryption at rest). Details: [queue-workers.md](queue-workers.md).

### Transactions and replica sets

`'transaction' => true` (on `storeWithSync()`, `updateWithSync()`, `destroyWithSync(true, $options)`) writes the document, its referenced children and the synchronous target writes on its connection in one MongoDB transaction, retried on transient errors. It needs a replica set or a sharded cluster: on a standalone server the server's error is thrown and nothing is written. Use it on endpoints where a partial write is not acceptable. See [transactions.md](transactions.md).

### Console commands

- Keep `APP_ENV` correct on every host: the guard of `drop:collection` and `mongo-sync:benchmark` is the environment name. A server with `APP_ENV=local` pointing to production data is not protected.
- **Back up before `drop:collection` or `mongo-sync:analyse --fix`** (`mongodump --db <db> --collection <c>` or a snapshot). `drop:collection` is not a `drop`: it calls `destroyWithSync()` on every document the model's query returns (global scopes apply, `SoftDeletes` models are soft-deleted), so referenced children with `onParentDelete = delete` and target copies are removed too, one document at a time and without a transaction. `--force` asks no confirmation.
- Run `mongo-sync:analyse` without `--fix` first and read the report. `--fix` treats the source side as authoritative, so it propagates whatever the sources hold (including references stored from unchecked payloads); run it with the tenant context your scopes need.
- Run `mongo-sync:benchmark` only on a dedicated database; your model listeners still run on its inserts and their side effects in other collections or services are not undone. See [console-commands.md](console-commands.md).

### Upgrades, rollback and migrations

- 4.x needs no data migration; referenced children gain `_sync_revision` on their next package write (missing means older). Before upgrading or rolling back: back up, drain the queue, deploy, `queue:restart`.
- 4.1 raised `laravel/framework` and `ext-mongodb` floors to releases without published advisories; Composer does not audit PHP extensions, so check `ext-mongodb` on every host (`composer check-platform-reqs`).
- Run `mongo-sync:analyse` after an upgrade or a restore from backup: a restored collection is not consistent with its targets until repaired.

## Reporting a vulnerability

Email **support@offlineagency.com** with a description, affected versions and a reproduction. Do not open a public GitHub issue for security problems.
