# Migrating from 3.x to 4.x

A concise path. The details are in [UPGRADE-4.0.md](../../UPGRADE-4.0.md) (3.x to 4.0) and [UPGRADE-4.1.md](../../UPGRADE-4.1.md) (4.0 to 4.1); read both when coming from 3.x, and the [CHANGELOG](../../CHANGELOG.md) for the full list.

## 1. Platform

- PHP 8.4+, Laravel ^12.77 | ^13.46, `ext-mongodb` 2.5.10+ ([installation.md](installation.md)).
- Drain the queue: 3.x `SyncTargetJob`s cannot be unserialised by 4.x.

```bash
composer require offline-agency/laravel-mongo-auto-sync:^4.1
```

## 2. Driver: `jenssegers/mongodb` to `mongodb/laravel-mongodb` 5

- `Jenssegers\Mongodb\...` becomes `MongoDB\Laravel\...`.
- `protected $collection` becomes `protected $table`.
- The key attribute is `id` (stored as `_id`); `DB::collection()` becomes `DB::table()`.

See [UPGRADE-4.0.md §1](../../UPGRADE-4.0.md#1-mongodb-driver-and-namespaces) and laravel-mongodb's own upgrade guide.

## 3. Code that changed

| 3.x | 4.x | Details |
| --- | --- | --- |
| Application helpers (`getBySlug()`, `getPublished()`, `hasPermission()`, `getPageMetaTag()`, `getAID()`, ...) | removed; copy them from `docs/upgrade/extracted_methods.php` | [§2](../../UPGRADE-4.0.md#2-removed-application-specific-methods) |
| generic `Exception` | `MongoAutoSyncException` subclasses | [§3](../../UPGRADE-4.0.md#3-exceptions), [error-handling.md](error-handling.md) |
| a full request could omit relationships | every relationship key required (or `request_type => partial`, or `missing_relationships = keep`) | [§4](../../UPGRADE-4.0.md#4-full-requests-must-contain-every-relationship-55) |
| `"0"` / `"false"` / invalid JSON read as empty | `InvalidRequestException`; send `""`, `"[]"`, `"null"` or `null` | [§5](../../UPGRADE-4.0.md#referenced-relationships-hasone--hasmany) |
| loosely typed helpers | native types (`TypeError` on wrong types) | [§4b](../../UPGRADE-4.0.md#4b-stricter-types) |
| `info` logs on every call | `debug` logs, only with `MONGO_AUTO_SYNC_LOGGING=true` | [§6](../../UPGRADE-4.0.md#6-logging) |
| `new SyncTargetJob(...)` with models | ids-only constructor, or `SyncTargetJob::dispatchFor()` | [§5](../../UPGRADE-4.0.md#synctargetjob-constructor) |

## 4. Behaviour to re-check

- **Sync mode**: synchronous by default, as in 3.x. Background sync is opt-in ([sync-modes.md](sync-modes.md)).
- **Target writes** are atomic updates: no Eloquent events fire on target models any more. Move logic that relied on target `saving` / `saved` events.
- **Non-editable fields** are copied to targets from the stored value, not the request.
- **Model events** fire once per `storeWithSync()` / `updateWithSync()` (4.1), and a listener returning `false` cancels the whole operation ([UPGRADE-4.1.md §3](../../UPGRADE-4.1.md#3-model-events-and-cancelled-operations)).
- **Target global scopes** are applied to target writes (4.1): targets outside the scope are no longer written ([UPGRADE-4.1.md §4](../../UPGRADE-4.1.md#4-target-writes)).
- **Referenced relationships** (`HasOne` / `HasMany`) need `foreignKey` and a matching relation method ([referenced-relationships.md](referenced-relationships.md)).
- **Console commands**: `drop:collection` needs `--force` outside `local` / `testing`; `check-config` and `analyse` exit with `1` on problems ([console-commands.md](console-commands.md)).

## 5. Verify

```bash
php artisan mongo-sync:check-config
php artisan mongo-sync:analyse
```

Then run your test suite against a database with real data, and compare a few target documents before and after a write.
