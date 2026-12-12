# API reference

The public API of 4.x, derived from `src/` and `config/`. Everything here is in the namespace `OfflineAgency\MongoAutoSync\...` unless stated. Classes and methods marked `@internal` in the source (for example `TargetWriter`, `IdBatch` except `flushCollations()`) are not part of the API.

## Models

| Class | Purpose |
| --- | --- |
| `Http\Models\MDModel` | Base class of every synced document. Extends `Eloquent\Model` (a `MongoDB\Laravel\Eloquent\Model`), uses the traits `MainMongoTrait`, `RelationshipMongoTrait`, `PlainMongoTrait`, `ModelAdditionalMethod`, `Helper`. Connection `mongodb`. |
| `Http\Models\DefaultMini` | Base class of embedded copies (mini models): an `MDModel` with `$primaryKey = 'ref_id'`. |
| `Http\Models\DefaultGeo` | Legacy: an `MDModel` keyed by `cadastralCode`. |
| `Http\Models\MSModel` | Legacy: a plain Eloquent model on the `mysql` connection. |
| `Extensions\MongoCollection` | The collection returned by package models: adds `hasItem($model)`, `moveFirst($id)`, `exist()`. |

`MDModel::SYNC_REVISION` = `'_sync_revision'`, the revision field of referenced children.

## Sync methods

```php
// src/Traits/MainMongoTrait.php (no native return types; documented as @return static / $this)
trait MainMongoTrait
{
    public function storeWithSync(Request $request, array $additionalData = [], array $options = [], array $target_additional_data = []) { /* ... */ }

    public function updateWithSync(Request $request, array $additionalData = [], array $options = [], array $target_additional_data = []) { /* ... */ }

    public function destroyWithSync($syncTargets = true, array $options = []) { /* ... */ }
}
```

All three throw `Exceptions\MongoAutoSyncException` subclasses ([error-handling.md](error-handling.md)).

| Parameter | Meaning |
| --- | --- |
| `$request` | `Illuminate\Http\Request` holding the items and the relationship payloads ([embedded-relationships.md](embedded-relationships.md#the-request-payload)). |
| `$additionalData` | Merged into the request before validation (`stdClass` values become arrays). |
| `$options` | See below. |
| `$target_additional_data` | Values that override the copy written on the targets: `[ModelOnTarget::class => ['<item>' => value]]` ([inverse-sync.md](inverse-sync.md#what-the-copy-contains)). |
| `$syncTargets` | `false`: delete the document only; targets and referenced children are left as they are. |

`storeWithSync()` / `updateWithSync()` return `fresh()` of the stored document (the instance itself when it does not exist, for example after a cancelled store). `destroyWithSync()` returns the instance. The request, options and `target_additional_data` of a call do not stay on the instance after it (4.1).

### Options of the sync methods

| Option | Methods | Type, default | Effect |
| --- | --- | --- | --- |
| `request_type` | store, update | string, full | `'partial'`: items and relationships missing from the request are kept; their targets are refreshed. Any other value: full request. |
| `sync_targets` | store, update | bool, `true` | `false`: no target written, no job dispatched for this instance during the call. Non-boolean: `InvalidConfigurationException`. |
| `transaction` | store, update, destroy | bool, `false` | `true`: one MongoDB transaction for the document, its referenced children and the synchronous target writes on its connection ([transactions.md](transactions.md)). Non-boolean: `InvalidConfigurationException`. |

## Scopes and target helpers (on any `MDModel`)

| Method | Purpose |
| --- | --- |
| `withoutTargetSync(callable $operation): mixed` | Run `$operation($model)` with target sync of this instance disabled (plain `save()` included). Nests; restored after exceptions. |
| `withCoalescedTargetSync(callable $operation): mixed` | Run `$operation($model)` dispatching at most one `SyncTargetJob` per relationship of this instance when the outermost scope ends (background sync). |
| `targetSyncEnabled(): bool` | `false` inside `withoutTargetSync()`. |
| `isCoalescingTargetSync(): bool` | `true` inside `withCoalescedTargetSync()`. |
| `updateRelationWithSync($miniModel, string $methodOnTarget, $isEOTarget, $isEMTarget): void` | On a target: upsert one copy, atomically, within the target's global scopes. |
| `removeRelationWithSync(string $methodOnTarget, mixed $refId, bool $isEOTarget, bool $isEMTarget): void` | On a target: remove the copy of source `$refId`. |
| `withWriteConstraint(Builder $owner, callable $operation): mixed` | Add the conditions of `$owner` to every update and delete of this instance during `$operation` (used for referenced children). |
| `assertFullRequestIsValid(Request $request): void` | Validate a full request for this model without writing. |
| `getItems(): array`, `getMongoRelation(): array` | The normalised `$items` / `$mongoRelation`; throw `InvalidConfigurationException` when they are not arrays. |
| `getRandom($size = 3)` | `$size` random models (a model when `$size` is `null`), sampled on the server with `$sample` through the model's query; `InvalidArgumentException` when fewer exist. |
| `getRandomRow(int $numberOfRandomRow = 0)` | Same sampling; a model for `1`, a collection otherwise; `InvalidRequestException` for a count below 1 or above the available documents. |
| `getId()`, `getCollection()` | The `id`; the collection (`$table`) name. |

`batchHandleSubTarget()`, `processAllRelationships()`, `fillAllItems()` and the other public methods of the traits are building blocks of the sync methods; `handleSubTarget()` is deprecated (use `batchHandleSubTarget()`).

## `$mongoRelation` keys

| Key | Types | Default | Meaning |
| --- | --- | --- | --- |
| `type` | all | required | `EmbedsOne`, `EmbedsMany`, `HasOne`, `HasMany`. |
| `model` | all | required | Embedded: the mini model stored in this document. Referenced: the child model (an `MDModel` keyed by `_id`). |
| `has-target` | all | `true` | `false`: no inverse copy (required for referenced relationships). |
| `modelTarget` | embedded with target | required | The target model. |
| `methodOnTarget` | embedded with target | required | The inverse relationship on the target. |
| `modelOnTarget` | embedded with target | required | The mini model of this document stored on the target. |
| `typeOnTarget` | embedded with target | `EmbedsMany` | `EmbedsMany` or `EmbedsOne`: type of the inverse. |
| `foreignKey` | referenced | required | The child field holding the parent key; must match the relation method. |
| `localKey` | referenced | `id` | The parent field the foreign key holds; cannot change once the parent is stored. |
| `onParentDelete` | referenced | not set | `'delete'` or `'retain'`: what `destroyWithSync()` does with the children. Not set: deleted only when the relationship has a target. |
| `clientIds` | referenced | `false` | `true`: new children may carry a client-chosen ObjectId (idempotent retries). |

Each key also needs a relation method of the same name (`embedsMany()`, `embedsOne()`, `hasMany()`, `hasOne()`). See [embedded-relationships.md](embedded-relationships.md) and [../referenced-relationships.md](../referenced-relationships.md).

## `$items` keys

| Option | Default | Meaning |
| --- | --- | --- |
| `is-ml` | `false` | Multi-language value (map of locales). |
| `is-md` | `false` | MongoDB date (`UTCDateTime`). |
| `is-editable` | `true` | `false`: written on store only; targets get the stored value. |
| `is-carbon-date` | `false` | On a mini model: the copied value is stored as `UTCDateTime`. |
| `is-array` | `false` | On a mini model: the copied value must be an array. |

On a mini model, `ref_id` is the key of the copy and holds the source `_id`.

## Configuration keys

`model_path`, `model_namespace`, `other_models`, `use_background_sync`, `queue_connection`, `queue_name`, `logging`, `missing_relationships`, `context_resolver`: see [configuration.md](configuration.md).

## Events

Eloquent events fire on the source as usual, once per `storeWithSync()` / `updateWithSync()` (one save), and on referenced children (written through their own sync methods). Target documents receive no events: they are written with atomic updates.

The package fires three model events of its own, through Eloquent's dispatcher, after a successful call:

| Event | Fired | Not fired |
| --- | --- | --- |
| `storeWithSync` | at the end of `storeWithSync()` | when a listener cancelled the save, or the call threw |
| `updateWithSync` | at the end of `updateWithSync()` | same |
| `destroyWithSync` | at the end of `destroyWithSync()` | when a `deleting` listener cancelled the delete |

The `storeWithSync` / `updateWithSync` listeners still see the call's request (`$model->getRequest()`). Listen to them by name, or map them in `$dispatchesEvents`:

```php
use Illuminate\Support\Facades\Event;

Event::listen('eloquent.updateWithSync: '.Post::class, function (Post $post) {
    // the post and, synchronously, its target copies are written
});
```

They are not in the model's observable events, so an observer method `storeWithSync()` is called only if the model adds the names to `$observables`.

## Background sync

`Jobs\SyncTargetJob` (final, `ShouldQueueAfterCommit`):

```php
final class SyncTargetJob implements ShouldQueueAfterCommit
{
    public static function dispatchFor(MDModel $source, string $method, array $relation, array $currentTargetIds, array $removedTargetIds): PendingDispatch { /* ... */ }

    public function __construct(
        string $sourceClass, int|string $sourceId, string $method, array $relation,
        array $currentTargetIds, array $removedTargetIds = [], array $requestData = [],
        array $targetAdditionalData = [], ?SyncContext $context = null,
    ) { /* ... */ }
}
```

`dispatchFor()` applies `queue_connection` / `queue_name` and captures the `SyncContext`; prefer it to the constructor. Behaviour: [queue-workers.md](queue-workers.md).

## Tenancy

- `Context\SyncContextResolver` (interface): `current(MDModel $source): ?string`, `run(string $tenant, callable $callback): mixed`.
- `Context\SyncContext` (readonly `connection`, `database`, `tenant`): the context a job carries.

See [multi-tenancy.md](multi-tenancy.md).

## Utilities

- `Helpers\IdBatch::flushCollations(): void`: forget the cached default collations of target collections (call it in long-running processes after recreating a collection).
- `Helpers\SyncHelper::refIds()`, `sameId()`, `idVariants()`: id helpers (typed: `123` and `"123"` differ).
- Global helpers (autoloaded from `src/syncUtils.php`): `ml()`, `cl()`, `isML()`, `isMD()`, `getTranslatedContent()`, `is_EM()`, `is_EO()`, `is_HM()`, `is_HO()`, `isEditable()`, `hasTarget()`, `isFillable()` and a few legacy request helpers.

## Exceptions

See [error-handling.md](error-handling.md).

## Console commands

See [console-commands.md](console-commands.md).
