# Test matrix: verified PHP, Laravel and MongoDB combinations

This file separates **current** evidence (the 4.0.0 and 4.1.0 releases) from **HISTORICAL** evidence (October 2026 runs on older heads and older dependency floors). Historical rows are kept as a record: they do not describe the current constraints and must not be quoted as current support.

## 4.0.0 release (`6088a1d` / merge `3a1fac8`) – CI run 48683094629 (2026-12-11)

Run [48683094629](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/runs/48683094629) on `6088a1dd482554b3c32d2d1ef0789df6057d2548`, conclusion `success`: every job passed (`Release` skipped, as on every non-`master` push). Numbers read from `gh run view 48683094629 --log` on 2026-12-11. They describe the 4.0.0 release: PR #40 was merged into `master` as `3a1fac8`, whose tree is identical to `6088a1d`. They **predate 4.1.0, described in the next section** (new tests, raised dependency floors).

| Job / cell | PHP / ext-mongodb | Laravel | laravel-mongodb / mongodb/mongodb | Pest summary |
| --- | --- | --- | --- | --- |
| `tests` PHP 8.4 / 8.5 x Laravel 12 / 13 x MongoDB 7.0 / 8.0 (8 cells) | 8.4.28 or 8.5.13 / 2.5.8 | 12.77.0 (Testbench 10.13.0) or 13.46.0 (Testbench 11.3.1) | 5.13.1 / 2.5.2 | each cell: 591 passed, 16 skipped (1928 assertions) |
| `tests` PHP 8.6 x Laravel 12 x MongoDB 7.0 / 8.0 (2 cells) | 8.6.0 / 2.5.8 | 12.77.0 | 5.13.1 / 2.5.2 | each cell: "605 deprecated, 2 risky (1928 assertions)", no failure. The deprecations come from Laravel 12 on PHP 8.6 (`spl_object_hash()` in `Illuminate/Container/Container.php`, `mb_split()` in `Illuminate/Support/Str.php`), not from the package; the 2 risky tests are in `tests/LoggingTest.php` (the log manager mock receives a `channel()` call when deprecations are logged) |
| coverage cell (PHP 8.4 / Laravel 13 / MongoDB 8.0) | 8.4.28 / 2.5.8 | 13.46.0 | 5.13.1 / 2.5.2 | `--coverage --min=100`: Total 100.0 % (the log prints the percentage only) |
| `reference` Laravel 12 / 13 | 8.4.28 | 12.77.0 / 13.46.0 | **5.12.2 / 2.5.0** (exact pins) | each: 591 passed, 16 skipped (1928 assertions) |
| `lowest` (lowest-safe) Laravel 12 / 13 | 8.4 / **2.4.0** | 12.77.0 / 13.46.0 (`--prefer-lowest`; Composer's security blocking skipped the older releases) | 5.12.2 / 2.4.2 | each: 591 passed, 16 skipped (1928 assertions) |
| `replica-set` MongoDB 8.0 | 8.4.28 | latest | latest | 606 passed, 1 skipped (1975 assertions); `tests/Compatibility/TransactionTest.php` 3 passed (7 assertions) |
| `lint` (Pint), `static-analysis` (PHPStan max) | 8.4 | latest | latest | pass |

PHP 8.6 + Laravel 13 is excluded from the matrix (no Pest release supports PHP 8.6 with Laravel 13).

Locally on the same head (PHP 8.5.13 + Xdebug, ext-mongodb 2.5.2, Laravel 13.46.0, laravel-mongodb 5.13.1, single-node MongoDB replica set): 606 passed, 1 skipped (1975 assertions), lines 100.00 % (1774/1774), PHPStan max 0 errors, Pint clean.

## 4.1.0 release (`917b8a1`, released 2026-12-12)

4.1.0 was released on 2026-12-12 from `master` at `917b8a101df0e6169be2f25c04f773fe52d0835d` (merge of PR #108). The CI run on that commit, [48969351508](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/runs/48969351508), concluded `success` (read with `gh run list` on 2026-12-12; per-cell numbers not transcribed). The tables below were recorded before the release, mostly from **local runs** on the developer's machine; the CI run on PR #108 is recorded at the end of this section.

Changes since 4.0.0, in four areas:
- **sampling**: `getRandom()` / `getRandomRow()` sample on the server through the scoped query and return what `get()` returns (before/after query callbacks, custom builders) (`tests/SamplingTest.php`);
- **analyse**: `mongo-sync:analyse` batches its target reads, with per-reference fallbacks (`tests/Console/AnalyseBatchingTest.php`);
- **writes**: target writes select one twin and carry the target scopes, cancelled events cancel the whole operation, referenced relations honour their window and options, minimal `SyncTargetJob` payload, per-id reads for result-shaping or collated target scopes, chunked target reads and writes, single-document writes on Queryable Encryption collections (`tests/Writes*Test.php`);
- **console and dependencies**: floors raised to `laravel/framework` ^12.77 | ^13.46 and `ext-mongodb` ^2.5.10 (first releases without published advisories on 2026-12-11; the CI `lowest` job now pins ext-mongodb 2.5.10), `drop:collection --force` guard, `mongo-sync:sync-collection` model validation, `mongo-sync:benchmark` cleanup on `SoftDeletes` models, executable README quickstart and documentation link checks.

### Integrated change (local)

| Check | Environment | Result |
| --- | --- | --- |
| Full suite with coverage (`--coverage --min=100`) | PHP 8.5.13, ext-mongodb 2.5.2, Laravel 13.46.0, laravel-mongodb 5.13.1, MongoDB 6.0.1 replica set | 917 passed, 1 skipped (standalone-only test), 3158 assertions, line coverage 100.0 % |
| Transaction tests (`tests/Compatibility/TransactionTest.php`, `tests/Referenced/TransactionOptionTest.php`, `tests/Regression/SyncJobAfterCommitTest.php`) | PHP 8.5.13, ext-mongodb 2.5.2, Laravel 13.46.0, laravel-mongodb 5.13.1, MongoDB 6.0.1 replica set | 19 passed, 1 skipped (63 assertions) |
| Full suite on a standalone server, final code, Docker matrix | PHP 8.4/8.5 × Laravel 12.77.0/13.46.0 × MongoDB 7.0.50/8.0.40 (Docker), laravel-mongodb 5.13.1; lowest (12.77.0/13.46.0, laravel-mongodb 5.12.2, mongodb/mongodb 2.4.2) and reference (laravel-mongodb 5.12.2, mongodb/mongodb 2.5.0) | each cell 868 passed, 50 skipped (transaction variants), 2938 assertions; PHP 8.6.0 × Laravel 12.77.0 × MongoDB 7.0/8.0: no failures, 916 deprecations from Laravel 12 (`spl_object_hash`, `mb_split`) and the 2 risky `LoggingTest` cases already present at 4.0.0; MongoDB 8.0 replica set: 917 passed, 1 skipped; ext-mongodb 2.5.10 (PHP 8.4.28, Docker, MongoDB 8.0 standalone, earlier round of this change): 715 passed, 39 skipped |
| PHPStan max, Pint, `composer validate --strict`, `composer audit` | PHP 8.5.13 | PHPStan 0 errors (1 targeted `@phpstan-ignore` in `src/`, 5 at 4.0.0; no baseline), Pint clean, validate and audit clean |

### Per-area runs before integration (local, each on `6088a1d` plus that area only)

These numbers describe each area on its own and are superseded by the integrated run above.

| Area | Environment | Result |
| --- | --- | --- |
| sampling | MongoDB 6.0 single-node replica set | 624 passed, 1 skipped (2092 assertions), lines 100.0 % |
| analyse | single-node replica set | 622 passed, 1 skipped (2042 assertions), lines 100.0 % |
| writes | single-node replica set | 699 passed, 1 skipped (2368 assertions), lines 100.0 %; standalone server: 662 passed, 38 skipped (2200 assertions) |
| console and dependencies | PHP 8.5.13 + Xdebug, ext-mongodb 2.5.2, Laravel 13.46.0, laravel-mongodb 5.13.1, single-node replica set | 626 passed, 1 skipped (2118 assertions), lines 100.0 % (1782/1782); `TransactionTest.php` 3 passed, `TransactionOptionTest.php` 11 passed, 1 skipped (standalone-only case) |
| console: lowest-safe Laravel 12 installed (`--prefer-lowest`: Laravel 12.77.0, laravel-mongodb 5.12.2, mongodb/mongodb 2.4.2, Testbench 10.0.0, Pest 3.8.5) | PHP 8.5.13, ext-mongodb 2.5.2, replica set | exit 0, 627 tests reported as deprecated (deprecations from Testbench 10.0.0 / symfony on PHP 8.5, 2118 assertions) |
| console: dependency resolution + `composer audit --locked` (no install) | platform PHP 8.4 / 8.5 / 8.6, ext-mongodb 2.5.10 | Laravel 12 and 13 latest, `--prefer-lowest` and the 5.12.2 reference resolve with no advisory; PHP 8.6 + Laravel 13 does not resolve (excluded, as above) |

Every area also reported PHPStan max with 0 errors and Pint clean on its own tree.

CI run [48949894373](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/runs/48949894373) on PR #108 (ext-mongodb 2.5.10 in every job): every job passed (PHP 8.4/8.5/8.6 × Laravel 12/13 × MongoDB 7.0/8.0, lowest-safe, reference, replica set with transactions, PHPStan, Pint; `Release` skipped on a non-`master` push).

## HISTORICAL evidence (October 2026; superseded, kept as a record)

Everything below was measured on older heads (`0c1bb44`, `52de868`, `f0d9d79`, …) with laravel-mongodb **5.11.0** and the dependency floors of that time (Laravel 12.69 / 13.30, ext-mongodb 2.4.0). Those floors are no longer accepted by `composer.json`: 5.11.0 and the Laravel releases below 12.77 / 13.46 have published security advisories, and so do ext-mongodb releases below 2.5.10.

Results of the verification runs for branch `fix/upstream-compatibility` (A). Every profile ran in an isolated copy of the branch with its own MongoDB database; the resolved lock file, logs, exit codes, PHP/extension versions and MongoDB server version/topology of each profile are kept as verification artifacts outside the repository (no `composer.lock` is committed).

Each profile ran: `composer validate --strict`, `composer audit`, `composer check-platform-reqs`, `vendor/bin/pest`, `vendor/bin/phpstan analyse --memory-limit=1G`, `vendor/bin/pint --test`, `git diff --check` (against `fix/pr-40-review`).

### HISTORICAL – executed locally, 2026-10-10, branch A at `0c1bb44`

| Profile | PHP / ext-mongodb | Laravel | laravel-mongodb | mongodb/mongodb | Testbench / Pest | MongoDB server | Pest | Static checks |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| REFERENCE L13 | 8.4.25 / 2.5.2 | 13.35.0 | 5.11.0 (exact) | 2.5.0 (exact) | 11.3.0 / 4.7.8 | 8.0.32 standalone | 332 passed, 3 skipped (1120 assertions) | all exit 0 |
| REFERENCE L12 | 8.4.25 / 2.5.2 | 12.69.3 | 5.11.0 (exact) | 2.5.0 (exact) | 10.12.0 / 4.7.8 | 8.0.32 standalone | 332 passed, 3 skipped | all exit 0 |
| LATEST-COMPATIBLE PHP 8.4 | 8.4.25 / 2.5.2 | 13.35.0 | 5.11.0 | 2.5.0 | 11.3.0 / 4.7.8 | 8.0.32 standalone | 332 passed, 3 skipped | all exit 0 |
| LATEST-COMPATIBLE PHP 8.5 | 8.5.10 / 2.5.2 | 13.35.0 | 5.11.0 | 2.5.0 | 11.3.0 / 4.7.8 | 8.0.32 standalone | 332 passed, 3 skipped | all exit 0 |
| LATEST-COMPATIBLE MongoDB 7.0 | 8.4.25 / 2.5.2 | 13.35.0 | 5.11.0 | 2.5.0 | 11.3.0 / 4.7.8 | 7.0.43 standalone | 332 passed, 3 skipped | all exit 0 |
| Replica set (transactions) | 8.4.25 / 2.5.2 | 13.35.0 | 5.11.0 | 2.5.0 | 11.3.0 / 4.7.8 | 8.0.32 replica set rs0 (1 node) | **335 passed, 0 skipped** (1127 assertions) | all exit 0 |
| LOWEST-SAFE L12 | 8.4.26 / **2.4.0** | **12.69.0** | 5.11.0 | **2.4.2** | 10.0.0 / 3.8.5 | 8.0.32 standalone | 332 passed, 3 skipped | Pest/validate/audit/platform exit 0; PHPStan and Pint exit 1 (*) |
| LOWEST-SAFE L13 | 8.4.26 / **2.4.0** | **13.30.0** | 5.11.0 | **2.4.2** | 11.0.0 / 4.4.1 | 8.0.32 standalone | 332 passed, 3 skipped | as above (*) |
| Consumer (no dev dependencies) | 8.4.25 / 2.5.2 | 13.35.0 (laravel/laravel skeleton) | 5.11.0 | 2.5.0 | none installed | 8.0.32 standalone | `consumer:check` 8/8 (package `src/` identical to `0c1bb44`): helpers, provider commands, model + query, sync path, MongoDB queue + worker, queue drained, no failed jobs, failed-job recording control | n/a |

The 3 skipped tests are the transaction tests (`tests/Compatibility/TransactionTest.php`), which need a replica set; they run in the replica set profile and in the CI `replica-set` job.

(*) With `--prefer-lowest` the dev tools and the framework resolve to their lowest versions (Pint 1.0.0; PHPStan 2.1.3 / Larastan 3.1.0 with Laravel 12.69.0; PHPStan 2.1.32 / Larastan 3.9.3 with Laravel 13.30.0). Pint 1.0.0 applies an older preset. PHPStan reports type mismatches in `src/` against the lowest framework stubs: `Relationships/EmbedsMany.php` (paginator generics of Laravel 12.69.0) and `Traits/ModelAdditionalMethod.php` (`raw()` closure parameter with Laravel 13.30.0). The runtime suite is green on these versions; static analysis is certified on the REFERENCE and LATEST profiles only.

Coverage (pcov, PHP 8.4, replica set, branch A at `0c1bb44`): **100.00 %** of lines (1342/1342), 335 tests passed (1127 assertions).

### HISTORICAL – CI jobs as configured in October 2026

| Job | Cells | Blocking |
| --- | --- | --- |
| `lint` (Pint), `static-analysis` (PHPStan) | PHP 8.4, latest | yes |
| `tests` | PHP 8.4/8.5 x Laravel 12/13 and PHP 8.6 x Laravel 12, x MongoDB 7.0/8.0 (10 cells; PHP 8.6 + Laravel 13 waits for a Pest release that supports PHP 8.6), coverage on PHP 8.4 / L13 / 8.0 | yes (no `continue-on-error`) |
| `reference` | laravel-mongodb 5.11.0 + mongodb/mongodb 2.5.0 on Laravel 12 and 13 | yes |
| `lowest` | ext-mongodb 2.4.0 (checked), `--prefer-lowest`, Laravel 12 and 13, Pest only | yes |
| `replica-set` | single-node rs0 on MongoDB 8.0; fails when the transaction tests are skipped or do not pass | yes |

### HISTORICAL – executed in CI only (not locally)

Run [38046934757](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/runs/38046934757) on `52de868`: all 17 checks pass (8 `tests` cells, `reference` L12/L13, `lowest` L12/L13 with ext-mongodb 2.4.0, `replica-set` with 335 passed and the 3 transaction tests passed, PHPStan, Pint). The first run on `c5a67db` failed in `reference`/`lowest` (`composer show` called with several packages) and in `replica-set` (ANSI colours broke the summary check); both were CI script defects, fixed in `52de868`.

| Cell | Status |
| --- | --- |
| PHP 8.4 x Laravel 12 x MongoDB 7.0 | CI `tests`, pass |
| PHP 8.5 x Laravel 12 (MongoDB 7.0 and 8.0), PHP 8.5 x Laravel 13 x MongoDB 7.0 | CI `tests`, pass |
| Lowest-safe on Laravel 12/13 (ext 2.4.0), reference on Laravel 12 | CI, pass (also run locally) |

### HISTORICAL – PHPStan at the maximum level (`f0d9d79`)

`phpstan.neon` is at `level: max` with no baseline. Static analysis was re-run with `vendor/bin/phpstan analyse --memory-limit=1G` on each head below and exits 0; the suite ran with coverage (pcov, PHP 8.4, MongoDB 8.0 replica set rs0):

| Head | PHPStan max | Pest | Line coverage |
| --- | --- | --- | --- |
| A `f0d9d79` | 0 errors | 356 passed | 100 % (1361/1361) |
| B `9d40378` (A merged) | 0 errors | 382 passed | 100 % (1366/1366) |
| C `b46c8dc` (A merged) | 0 errors | 379 passed | 100 % (1417/1417) |
| local integration A+B+C | 0 errors | 405 passed | 100 % (1422/1422) |

CI run [38049066147](https://github.com/offline-agency/laravel-mongo-auto-sync/actions/runs/38049066147) on `f0d9d79`: all 17 checks pass (the B and C heads too). The per-profile rows at the top of this file were run locally on `c5a67db` and were not re-run locally after this change; their CI cells were.

## Not executed anywhere (no support is claimed from these cells)

Updated on 2026-12-11 for the current matrix; the October list is kept below it.

| Cell | Reason |
| --- | --- |
| Transactions on Laravel 12, on PHP 8.5 / 8.6, or on the lowest-safe stack | the `replica-set` job uses PHP 8.4 with the latest Laravel 13 only |
| PHP 8.6 x Laravel 13 | not installable (Pest) |
| ext-mongodb 2.5.10 (the new floor) | first run in CI after this change; locally the suite ran on 2.5.2 |
| Replica set with MongoDB 7.0, multi-node replica set, sharded cluster | not run |
| PHP 8.3 and lower | not supported (issue #82) |

### HISTORICAL – not executed in October 2026

| Cell | Reason |
| --- | --- |
| Transactions on Laravel 12, on PHP 8.5, or on the lowest-safe stack | replica set runs use PHP 8.4 / Laravel 13 latest only |
| LOWEST-SAFE with PHP 8.5 or MongoDB 7.0 | not run |
| ext-mongodb other than 2.4.0 and 2.5.2 (for example 2.5.4, the current PECL release) | not run |
| Replica set with MongoDB 7.0, multi-node replica set, sharded cluster | not run |
| `mongodb/mongodb` 1.21 / `ext-mongodb` 1.21 | not supported by this package |
| PHP 8.3 and lower | not supported (issue #82) |
| Consumer on Laravel 12 | not run (consumer verified on Laravel 13 only) |

Branches B (#55) and C (#43), separately and combined, are verified in their pull requests.
