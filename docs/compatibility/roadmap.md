> **Legacy / historical:** proposals recorded during the 4.0 cycle; items are not implemented unless the CHANGELOG says so (some, such as E, shipped in 4.0). Current documentation: [docs/4.x/README.md](../4.x/README.md).

# Roadmap (proposals, not implemented)

Proposals that came out of the upstream alignment and of the review of #55/#43. Each one needs its own PR, its own tests and an explicit compatibility note. Priorities: **P1** data integrity or security, **P2** correctness/compatibility, **P3** features and tooling.
Evidence: **REPRODUCED** (observed with a test or probe; probes kept outside the repository), **STATIC** (read in the code).

| ID | Priority | Topic | Evidence | Proposed PR |
| --- | --- | --- | --- | --- |
| B | P1 | Concurrent workers can write old values | FIXED in 4.2.0: B1 stale writes refused, B2 sync/queue parity opt-in | `fix/p1-sync-correctness` |
| C | P0 (F02) | Jobs ignore the data connection (tenants) | FIXED, merged into `develop` (in PR #40) | `feat/f02-sync-context` |
| A | **P0 – blocker for releasing 4.0** | Referenced relationships ownership (#46) | FIXED and included in develop (#93, #99, #106) | `feat/46-safe-referenced-writes` |
| D-adapter | P2 | Package embedded relations vs laravel-mongodb relations | REPRODUCED | `refactor/embedded-relations-upstream` |
| G | P2 | Growth limits (payload, fan-out, document size) | IMPLEMENTED (opt-in, 4.4.0) | `feat/p2-limits-diagnostics` |
| R3 | P2 | Embedded increment events | REPRODUCED | part of D-adapter |
| R7 | P3 | Dead `$dates` configuration | STATIC | `chore/dates-casts` |
| E | P3 | Disable target sync per operation (#45/#47) | IMPLEMENTED, merged into `develop` (#94) | `feat/45-target-sync-opt-out` |
| F | P3 | Advanced analyser | IMPLEMENTED (4.4.0) | `feat/p2-limits-diagnostics` |
| H | P3 | Reproducible benchmark (#44) | PUBLISHED: results of 4.1.0 (in 4.5.0) and of 4.6.0 ([BENCHMARK.md](../../BENCHMARK.md)); #44 closed | `docs/44-benchmark-results` |
| I | P3 | PHP 8.3 (#82) | STATIC | maintainer decision |
| D-coalescing | — | Coalescing A -> B -> C | REPRODUCED: no defect | none |
| F09 | P1 | Durable delivery of background sync (crash between the source write and the enqueue) | REPRODUCED (`tests/Outbox/DurableOutboxTest.php`), IMPLEMENTED opt-in in 4.3.0 ([durable-sync.md](../4.x/durable-sync.md)) | `feat/p1-durable-outbox` |
| U | P2 | laravel-mongodb 5.11: deferred callbacks of a rolled-back `transaction()` run at the next commit | REPRODUCED | report upstream (mongodb/laravel-mongodb) |

## B. Concurrency (P1)

- **Status (B1, stale writes):** fixed in 4.2.0. Sources carry `_sync_revision` (incremented atomically by every package write) and `_sync_epoch` (incarnation); every target write is stamped and conditional on the `_sync_refs` entry of the source on the target (one pipeline update, atomic per document; compare-and-set on Queryable Encryption collections); removals and deletions leave tombstones. Reproduced deterministically with barriers on the `saved` and `retrieved` events, for the synchronous and the queued path, reordered / duplicate / delayed jobs, A -> B -> C moves, delete vs stale update, re-insertion with the same `_id`, two sources on one target, ObjectId / string ids, two databases, 4.1 documents: `tests/Concurrency/StaleWriteTest.php`, `tests/Concurrency/StampedWriteRulesTest.php`. What is and is not guaranteed: [docs/4.x/concurrency.md](../4.x/concurrency.md).
- **Status (B2, sync / queue parity for `EmbedsOne` targets):** the synchronous path leaves the source in the `EmbedsOne` targets it stops referencing or when it is deleted (documented 3.x behaviour), the job removes it. Kept as the default; the `clean_embeds_one_targets` option gives the synchronous path the job's behaviour (`tests/Concurrency/SyncQueueParityTest.php`).
- The text below is the original analysis.

- Reproduced: worker A loads the source (v1); worker B saves v2 and runs its job; A then writes its mini model: the target keeps **v1** while the source holds v2 (deterministic barrier on the model `retrieved` event, probe kept outside the repository). Membership (which targets hold the source) is correct; the values are not.
- Proposal: store the source `updated_at` (or a version counter) in each mini model and write it with a conditional update (`$set` only when the stored version is older); a job that loses the race re-reads the source or stops. Test with the same barrier, plus delete/update and retry interleavings and two sources on the same target.
- Compatibility: adds a field to the mini models (persisted format), no migration required (missing version = older).

## C. Tenants and connections (P1)

- **Status:** fixed (`SyncContext`, `SyncContextResolver`, `tests/Context/SyncContextTest.php`, `docs/tenancy.md`) and included in `develop` / the PR #40 head (verified on `6088a1d`). Reproduced again on `8aee971` before the fix: synchronously, a source on `tenant_b` wrote its target in the default database. The text below is the original analysis.

- Reproduced: a source saved on another connection (`setConnection('tenant2')`) dispatches a job that carries only class and id; the worker loads the source from the default connection, does not find it and only performs removals: the target is never updated, silently.
- Proposal: carry the source connection name in the payload (`SyncTargetJob::$sourceConnection`, default null = model default), resolve source and targets on it, restore the previous default after exceptions; keep queue connection and data connection distinct. Tests: same id in two databases, worker with a different default connection, exception during the job.
- Compatibility: new optional constructor argument (pending jobs keep working with the default connection).

## A. Referenced relationships ownership (#46, P0 – blocker for releasing 4.0)

- **Status:** implemented (`ReferencedWritePlanner`, `tests/Referenced/*`, `docs/referenced-relationships.md`) and included in the PR #40 head through #93, #99 and #106 (verified on `6088a1d`). The text below is the original analysis.

- The security review reproduced the take-over end to end: `storeWithSync()` of an attacker's author with `books=[{"id": "<victim book id>", "title": "stolen", "is_admin": true}]` renamed the victim's book, set `is_admin` and moved it to the attacker. This is 4.0 code (not in 3.x); it must be fixed, or referenced relationship sync disabled, before 4.0 is released.

- Reproduced (triage): updating parent A with a child id of parent B takes the child over (lookup not scoped, foreign key rewritten); any payload key is written on the child; an unknown id creates a new child; children saved with `has-target => false` are never deleted by `destroyWithSync()`.
- Proposal: scope the lookup to the relation (`$parent->relation()->whereKey($id)`), allow only the related model's `$items`, reject unknown ids, preflight every id before deleting; no implicit cascade. Test with parents A/B: an id of B in an update of A changes no document.
- Compatibility: stricter input (payloads with foreign ids or extra keys are rejected).

## D-adapter. Embedded relation classes (P2)

- Reproduced: the package relations extend Illuminate `Relation`, not `MongoDB\Laravel\Relations\EmbedsOneOrMany`, so laravel-mongodb features gated by `instanceof` are unavailable (`withCount`/`withSum` on embedded relations throw `LogicException`, `tests/Compatibility/AggregateParityTest.php`). Upstream fixes in its relations are not inherited (STATIC: `toBase()` not cloned for nested relations, no eager loading in `toCollection()`, `getUpdateValues()` without `$` operators).
- Proposal: make `OfflineAgency\MongoAutoSync\Relationships\*` extend the laravel-mongodb relations and keep only the package delta (sync hooks, `count`, `createMany`, EmbedsOne eager loading), verified by differential tests against native models (parentRelation, save/update/delete, eager loading, nested embedded, custom keys, returned classes and collections). Includes the embedded `increment()` events (R3): the package fires `saving`/`saved` and an extra `updating`, native fires `updating`/`updated` only.
- Compatibility: class hierarchy change (consumers type-hinting `Illuminate\Database\Eloquent\Relations\Relation` keep working; code relying on the extra events must be reviewed). Not done in this round: it must not be faked with artificial type checks.

## G. Growth limits (P2)

- **Status:** implemented as opt-in limits (`limits` configuration, `SyncLimitExceededException`, `tests/Limits/SyncLimitsTest.php`, [docs/4.x/operations.md](../4.x/operations.md#growth-limits)). The text below is the original analysis.

- STATIC: no limit on the size of a relationship payload, on the number of targets per source (fan-out) or on the size of a target's embedded list; a target near 16 MB fails with a driver error.
- Proposal: configurable limits checked before writing, with an explicit `InvalidRequestException`/job failure instead of silent truncation.

## U. Upstream transaction callbacks (P2)

- Reproduced on a replica set: after `DB::connection('mongodb')->transaction()` throws, `transactionLevel()` stays 1 and an `afterCommit` callback registered inside it runs at the next committed transaction (`ManagesTransactions::transaction()` rethrows before resetting the state). With `after_commit` queues this dispatches jobs of rolled-back writes; `SyncTargetJob` reloads the stored state, so the effect is limited to extra work. Proposal: report upstream with the reproduction; no workaround in the package.

## R7. `$dates`

- STATIC: Laravel 12/13 `getDates()` ignores the `$dates` property; `MDModel::$dates` and test models still declare it. Proposal: remove it and document date casts.

## E. Disable target sync per operation (#45/#47, P3)

- **Status:** implemented (`withoutTargetSync()`, `sync_targets`) and merged into `develop` in #94; the proposal below is the original analysis.

- Proposal: a scoped switch (`MDModel::withoutTargetSync(fn () => ...)`) that disables only the target sync (sync path and observer dispatch), not other model events; nesting-safe and restored after exceptions; tested with persistent workers.

## F. Advanced analyser (P3)

- **Status:** implemented: `--deep` (stale, duplicate, orphan), `--dry-run`, `--remove-orphans`, `--model` / `--ids` / `--limit`, `--format=json`, exit codes 2 and 3 (`tests/Console/AnalyseDiagnosticsTest.php`, [docs/4.x/operations.md](../4.x/operations.md#analyse-and-repair)). Authoritative side: the stored source for stale/duplicate/missing copies; orphan removal needs `--remove-orphans`. Checkpoints are not implemented. The text below is the original analysis.

- Proposal: compare embedded values (stale copies), duplicates, malformed payloads, orphan copies on the target side, JSON output, model/relation filters and checkpoints. Before any new repair, define the authoritative side (source vs target) per relation.

## H. Benchmark (#44, P3)

- Fixed (#105, `fix/benchmark-command-data-loss`; SoftDeletes leftovers fixed in 4.1.0): `mongo-sync:benchmark` touched and deleted the first N documents of the collection, which could be existing data; it now works only on the documents it inserts, cleans up in `finally` and runs only in `local`/`testing` unless `--force`. Since 4.4.0 the command is labelled as a CRUD diagnostic, its batched read is averaged per query (it was divided by the number of documents) and `--payload` stores a filler field; the comparative benchmark lives in `offline-agency/laravel-mongodb-blog`. Still open: run only on a dedicated database/collection, measure write response time and time to consistency separately (background sync), compare with MySQL on the same hardware, publish the reproducible script and raw results.

## I. PHP 8.3 (#82, P3)

- `php ^8.4` is a project decision; `php -l` on 8.3 is not evidence of support. Supporting 8.3 needs CI cells on 8.3 for every framework family and the lowest-safe profile.

## D-coalescing. A -> B -> C (no defect)

- Reproduced: moving a source A -> B -> C and running the jobs in reverse order leaves A = 0, B = 0, C = 1 copies: each job reloads the stored source, so every destination is cleaned. No `ShouldBeUnique` is used.

## Release controls (proposal)

- Release only from `master` after a green `CI` run on the exact SHA being tagged (the release workflow already uses the `workflow_run` head SHA); restrict `workflow_dispatch` releases to `master`. No change to secrets or branch protection is made by this work.
