# Compatibility

Sources: `composer.json` (constraints), `.github/workflows/build-ci.yml` (what CI runs) and [../compatibility/test-matrix.md](../compatibility/test-matrix.md) (the recorded runs and exact versions).

## Package versions

| Package | PHP | Laravel | Driver | Status |
| --- | --- | --- | --- | --- |
| 4.1 | ^8.4 (tested: 8.4, 8.5, 8.6) | ^12.77 \| ^13.46 | `mongodb/laravel-mongodb` ^5.12.2, `ext-mongodb` ^2.5.10 | current |
| 4.0 | ^8.4 (tested: 8.4, 8.5, 8.6) | ^12.69 \| ^13.30 | `mongodb/laravel-mongodb` ^5.12.2, `ext-mongodb` ^2.4 | superseded by 4.1 |
| 2.x / 3.x | >= 7.4 | 5.x - 8.x | `jenssegers/mongodb` | legacy, documented at https://docs.offlineagency.com/laravel-mongo-auto-sync/ (3.x only) |

`mongodb/mongodb` < 2.4.2 is a declared conflict in every 4.x release. Each 4.1 floor is the first release without a published security advisory (checked on 2026-12-11): see [UPGRADE-4.1.md](../../UPGRADE-4.1.md#1-requirements).

## What CI runs (4.1)

| Job | PHP | Laravel | MongoDB server | Dependencies |
| --- | --- | --- | --- | --- |
| `tests` matrix | 8.4, 8.5, 8.6 | 12.\*, 13.\* (PHP 8.6 with Laravel 12 only) | 7.0, 8.0 standalone | latest allowed, `ext-mongodb` 2.5.10 |
| coverage cell (100 % line coverage required) | 8.4 | 13.\* | 8.0 | latest allowed |
| Reference | 8.4 | 12.\*, 13.\* | 8.0 | exact `mongodb/laravel-mongodb` 5.12.2 and `mongodb/mongodb` 2.5.0 |
| Lowest-safe | 8.4 | 12.77, 13.46 (`--prefer-lowest`) | 8.0 | `ext-mongodb` 2.5.10, `mongodb/mongodb` 2.4.2, laravel-mongodb 5.12.2 |
| Replica set | 8.4 | latest | 8.0 single-node replica set | transaction tests must not be skipped |
| Pint, PHPStan (max level, no baseline) | 8.4 | latest | n/a | |

PHP 8.6 with Laravel 13 is excluded: no Pest release supports that combination yet. On PHP 8.6, Laravel 12 emits deprecations (`spl_object_hash()`, `mb_split()`); the suite passes.

## MongoDB server

- Tested: 7.0 and 8.0 standalone, 8.0 replica set.
- Transactions (`'transaction' => true`) need a replica set or a sharded cluster; sharded clusters are not tested.
- Target collections with Queryable Encryption take a dedicated write path that is tested only for its decision and command shapes, not against a real deployment.
- Batched target reads use `listCollections` (privilege needed for batching).

## Differences from laravel-mongodb

Package models extend laravel-mongodb's `MongoDB\Laravel\Eloquent\Model` through `OfflineAgency\MongoAutoSync\Eloquent\Model`, with their own Eloquent builder and embedded relation classes. The differences are listed in [../compatibility/upstream-map.md](../compatibility/upstream-map.md).
