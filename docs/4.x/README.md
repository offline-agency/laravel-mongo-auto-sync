# Laravel MongoDB Auto Sync 4.x documentation

`offline-agency/laravel-mongo-auto-sync` keeps the denormalized (embedded) copies of Laravel MongoDB documents in sync: you declare an `EmbedsOne` / `EmbedsMany` relationship and its inverse once, and every `storeWithSync()`, `updateWithSync()` and `destroyWithSync()` writes the source and updates or removes its copy on every target document, synchronously or in the background on a Laravel queue.

This is the canonical documentation of the 4.x line. It is versioned with the code: every page and link describes the code of the same commit. Pages cite the source files they are based on (`src/...`), so you can check any statement against the code.

The external site https://docs.offlineagency.com/laravel-mongo-auto-sync/ documents **3.x only** (legacy: `jenssegers/mongodb`, Laravel 5.x - 8.x, outdated Composer name). Do not use it for 4.x.

## Getting started

| Page | What it answers |
| --- | --- |
| [Getting started](getting-started.md) | The concepts (source, target, mini model, inverse) and the shortest path to a working sync |
| [Installation](installation.md) | Requirements, `composer require`, the MongoDB connection, publishing the config |
| [Configuration](configuration.md) | Every key of `config/laravel-mongo-auto-sync.php` and its environment variable |
| [Migrating from 3.x to 4.x](migration-3x-to-4x.md) | The upgrade path, with links to the detailed upgrade guides |
| [Upgrading from 4.1 to 4.2](../../UPGRADE-4.2.md) (Unreleased) | Revision fields on sources and targets, `clean_embeds_one_targets`, the message of a non-writable field |

## Guides by task

Each of these pages contains an example that `tests/Docs/ExamplesTest.php` runs against MongoDB.

| Page | What it answers |
| --- | --- |
| [Inverse embedded relationship synchronization](inverse-embedded-relationship-sync.md) | Which Eloquent changes keep inverse copies in sync: plain `save()` / `delete()` vs the `*WithSync()` methods, reciprocal declarations, mini models, the observer in background mode |
| [Queue-backed denormalized document synchronization](queued-denormalized-sync.md) | Background sync end to end: configuration, worker, eventual consistency, retries, failure and ordering limits |
| [Denormalized read models](denormalized-read-models.md) | References vs mutable projections vs immutable snapshots, with product / category / order and article / category examples |
| [EmbedsOne and EmbedsMany propagation](embedsone-embedsmany-propagation.md) | What create, update, move and delete write on each inverse shape, in both modes, and the known `EmbedsOne` delete limitation |
| [FAQ](faq.md) | Short answers to the common questions, with links |
| [Alternatives](alternatives.md) | Hand-written observers, references and `$lookup`, change streams, event sourcing, SQL projections: when each is the better choice |

## Guides

| Page | What it answers |
| --- | --- |
| [Embedded relationships](embedded-relationships.md) | `$items`, `$mongoRelation`, mini models, request payloads, full and partial requests |
| [Inverse sync](inverse-sync.md) | What is written on the targets, when, and with which values |
| [Referenced relationships](referenced-relationships.md) | `HasOne` / `HasMany` children written through their parent (summary) |
| [Synchronous vs background sync](sync-modes.md) | The two sync modes, how to switch, and per-operation opt-outs |
| [Transactions](transactions.md) | The `'transaction' => true` option, replica-set requirement, atomicity limits |
| [Multi-tenancy and connections](multi-tenancy.md) | Sources on other connections and tenant databases (summary) |
| [Nested targets](nested-targets.md) (Unreleased, experimental) | Declared copies inside the embedded documents of a target: paths, validation, fan-out budget |

## Operations

| Page | What it answers |
| --- | --- |
| [Queue workers](queue-workers.md) | Running workers for `SyncTargetJob`, retries, failed jobs, deploys |
| [Durable background sync](durable-sync.md) (Unreleased) | Opt-in transactional outbox: intents committed with the source write, the `mongo-sync:outbox` worker |
| [Change streams](change-streams.md) (Unreleased) | `mongo-sync:watch`: syncing writes made outside the package, running it in production, guarantees and limits |
| [Consistency model](consistency.md) | Idempotency, concurrency, stale writes, eventual consistency, job ordering |
| [Performance tuning](performance.md) | Cost model of a sync, fan-out, document size, indexes, chunking |
| [Console commands](console-commands.md) | Every Artisan command of the package: signature, options, exit codes |
| [Troubleshooting](troubleshooting.md) | Symptoms, causes and fixes |
| [Operations runbook](operations.md) (Unreleased) | Growth limits, `mongo-sync:analyse --deep` / `--dry-run` / JSON, repair, exit codes |

## Reference

| Page | What it answers |
| --- | --- |
| [API reference](api-reference.md) | Public classes and methods, options, `$mongoRelation` and `$items` keys, config keys, events |
| [Error handling](error-handling.md) | Every exception class and when it is thrown |
| [Security and data integrity](security.md) | What the package validates, what it leaves to your application, safe operation of workers and console commands |
| [Known limitations](known-limitations.md) | Consolidated known issues of 4.0 and 4.1 |
| [Compatibility](compatibility.md) | Supported PHP, Laravel, laravel-mongodb, ext-mongodb and MongoDB versions |
| [Native interoperability](native-interoperability.md) (Unreleased) | Embedded relations compared with the native laravel-mongodb ones: supported and unsupported APIs |

Topic pages kept at their historical location (linked from the CHANGELOG and the upgrade guides):

- [Referenced relationships, full reference](../referenced-relationships.md): ownership, revisions, client ids, lifecycle, transactions.
- [Database and tenant context](../tenancy.md): `SyncContext`, `context_resolver`, payload versions.

Compatibility evidence:

- [Test matrix](../compatibility/test-matrix.md): the verified PHP / Laravel / MongoDB combinations and CI runs.
- [Differences from `mongodb/laravel-mongodb`](../compatibility/upstream-map.md).

## Project

| Topic | Where |
| --- | --- |
| Project README and quickstart (executed by `tests/Console/ConsoleReadmeQuickstartTest.php`) | [README.md](../../README.md) |
| Benchmark | [BENCHMARK.md](../../BENCHMARK.md) |
| Security policy and vulnerability reporting | [security.md](security.md#reporting-a-vulnerability) |
| Contributing | [CONTRIBUTING.md](../../CONTRIBUTING.md) |
| Concurrent writers of a source: stale-write protection of target copies (Unreleased) | [concurrency.md](concurrency.md) |
| Changelog | [CHANGELOG.md](../../CHANGELOG.md) |
| Upgrade guides | [3.x to 4.0](../../UPGRADE-4.0.md), [4.0 to 4.1](../../UPGRADE-4.1.md), [4.1 to 4.2](../../UPGRADE-4.2.md) (Unreleased) |
| Historical: issue triage before the 4.0.0 release | [compatibility/issue-triage.md](../compatibility/issue-triage.md) |
| Proposals, **not implemented** | [compatibility/roadmap.md](../compatibility/roadmap.md) |

### Designs not implemented in 4.x

These documents are designs pending approval. They describe possible future behaviour, **not** what any 4.x release does: do not rely on them.

- [Stale-write protection for projections (F03)](../architecture/stale-write-protection.md): implemented, with changes, in the Unreleased version, see [concurrency.md](concurrency.md)
- [Durable delivery of target sync (F09)](../architecture/durable-sync-delivery.md): implemented as an opt-in outbox in the Unreleased version, see [durable-sync.md](durable-sync.md)
- [Recursive target synchronisation (F10)](../architecture/recursive-target-sync.md): declared nested targets are implemented as an experimental opt-in in the Unreleased version, see [nested-targets.md](nested-targets.md)
- [Projection registry and services (F11)](../architecture/projection-services.md)
- [External-write change-stream adapter (F22)](../architecture/change-stream-adapter.md): implemented in the Unreleased version as `mongo-sync:watch`, see [change-streams.md](change-streams.md).
- [Geospatial utilities (proposal)](../proposals/geospatial-utilities.md)

## Maintainer handoff

Notes for the maintainers about work outside this repository (repository settings, the legacy documentation site, package directories). They are proposals: nothing in them has been applied or submitted.

- [GitHub repository metadata and composer.json links](../handoff/github-metadata.md)
- [Migration of the external 3.x documentation site](../handoff/external-docs-migration.md)
- [Package directory refresh drafts](../handoff/directory-refresh-drafts.md)
- [Discovery retest protocol](../handoff/discovery-retest-protocol.md)
