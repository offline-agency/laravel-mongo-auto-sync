# Laravel MongoDB Auto Sync 4.x documentation: automatic sync of inverse embedded relationships

`offline-agency/laravel-mongo-auto-sync` 4.x keeps denormalized (embedded) copies of Laravel MongoDB documents in sync, synchronously or in the background on a Laravel queue. This index is versioned with the code: every link points to a file of this repository at the same commit.

The site https://docs.offlineagency.com/laravel-mongo-auto-sync/ documents **3.x only** (`jenssegers/mongodb`, Laravel 5.x - 8.x) and shows an outdated Composer name; it does not apply to 4.x.

## Getting started

| Topic | Where |
| --- | --- |
| Installation and requirements (PHP 8.4 - 8.6; 4.1: Laravel 12.77+ / 13.46+, `mongodb/laravel-mongodb` 5.12.2+, `ext-mongodb` 2.5.10+; 4.0.0: Laravel 12.69+ / 13.30+, `ext-mongodb` 2.4+) | [README: Installation](../../README.md#installation) |
| Quickstart: two models with an inverse `EmbedsMany`, the request payloads, `storeWithSync()` / `updateWithSync()` and the stored documents (executed by `tests/Console/ConsoleReadmeQuickstartTest.php`) | [README: Quickstart](../../README.md#quickstart-embedded-sync-in-40) |
| Synchronous vs background (queue) sync, limits side by side | [README: Synchronous vs background sync](../../README.md#synchronous-vs-background-queue-sync) |
| Configuration keys and environment variables | [README: Configuration](../../README.md#configuration) |
| Upgrading from 3.x (driver, namespaces, removed methods, exceptions, full requests) | [UPGRADE-4.0.md](../../UPGRADE-4.0.md) |
| Upgrading from 4.0 to 4.1 (dependency floors, scoped target writes, events, sampling, console commands) | [UPGRADE-4.1.md](../../UPGRADE-4.1.md) |
| Upgrading from 4.1 to 4.2, Unreleased (revision fields, `clean_embeds_one_targets`, exception message of a non-writable field) | [UPGRADE-4.2.md](../../UPGRADE-4.2.md) |

## Embedded and referenced relationships

| Topic | Where |
| --- | --- |
| Background sync with `SyncTargetJob`: eventual consistency, coalescing, transactions | [README: Background sync](../../README.md#background-sync), [UPGRADE-4.0.md §5](../../UPGRADE-4.0.md#5-background-sync-opt-in) |
| Durable background sync (opt-in transactional outbox, `mongo-sync:outbox` worker) | [durable-sync.md](durable-sync.md) |
| Disabling target sync for one operation (`sync_targets`, `withoutTargetSync()`, `destroyWithSync(false)`) | [README](../../README.md#disabling-target-sync-for-one-operation) |
| Referenced relationships (`HasOne` / `HasMany`): ownership, revisions, client ids, transactions | [referenced-relationships.md](../referenced-relationships.md) |
| Connections and tenant databases (`SyncContext`, `context_resolver`) | [tenancy.md](../tenancy.md) |
| Concurrent writers of a source: stale-write protection of target copies, what is and is not guaranteed (Unreleased) | [concurrency.md](concurrency.md) |

## Console commands

`mongo-sync:check-config`, `mongo-sync:analyse [--fix]`, `mongo-sync:outbox` ([durable-sync.md](durable-sync.md)), `mongo-sync:sync-collection {model}`, `mongo-sync:benchmark {model} {count} [--force]`, `drop:collection {collection_name} [--force]`, `model-doc:generate`: [README: Console Commands](../../README.md#console-commands). Benchmark notes: [BENCHMARK.md](../../BENCHMARK.md).

## Limits, compatibility and status

| Topic | Where |
| --- | --- |
| Known issues of 4.1 and 4.0 | [CHANGELOG: Known issues](../../CHANGELOG.md#known-issues) |
| Verified PHP / Laravel / MongoDB combinations and CI evidence | [compatibility/test-matrix.md](../compatibility/test-matrix.md) |
| Status of the issues addressed by 4.0 | [compatibility/issue-triage.md](../compatibility/issue-triage.md) |
| Open proposals (concurrency, growth limits, benchmark, …) | [compatibility/roadmap.md](../compatibility/roadmap.md) |
| Differences from `mongodb/laravel-mongodb` | [compatibility/upstream-map.md](../compatibility/upstream-map.md) |

## Designs not implemented in 4.0

These documents are designs pending approval: they describe possible future behaviour, not what 4.0 does.

<<<<<<< HEAD
- [Stale-write protection for projections (F03)](../architecture/stale-write-protection.md)
- [Durable delivery of target sync (F09)](../architecture/durable-sync-delivery.md): implemented as an opt-in outbox, see [durable-sync.md](durable-sync.md)
=======
- [Stale-write protection for projections (F03)](../architecture/stale-write-protection.md): implemented, with changes, in the Unreleased version, see [concurrency.md](concurrency.md)
- [Durable delivery of target sync (F09)](../architecture/durable-sync-delivery.md)
>>>>>>> upstream/master
- [Recursive target synchronisation (F10)](../architecture/recursive-target-sync.md)
- [Projection registry and services (F11)](../architecture/projection-services.md)
- [External-write change-stream adapter (F22)](../architecture/change-stream-adapter.md)
- [Geospatial utilities (proposal)](../proposals/geospatial-utilities.md)
