# Native interoperability with mongodb/laravel-mongodb

`OfflineAgency\MongoAutoSync\Eloquent\Model` (and so `MDModel`) extends `MongoDB\Laravel\Eloquent\Model`, but its `embedsMany()` / `embedsOne()` return the package's own relation classes (`OfflineAgency\MongoAutoSync\Relationships\EmbedsMany` / `EmbedsOne`), which extend Illuminate's `Relation`, not `MongoDB\Laravel\Relations\EmbedsOneOrMany`. This page lists what is verified to behave as the native relations, and what does not. The evidence is `tests/Compatibility/NativeInteroperabilityTest.php` (a native and a package model on the same collection, compared field by field) and the older differential tests in `tests/Compatibility/` (`AggregateParityTest`, `EmbeddedListTest`, `ModelParityTest`, `BuilderParityTest`).

## Same behaviour as native relations (locked by tests)

| Area | What is compared |
| --- | --- |
| Hydration | `$parent->lines` is an Eloquent collection of the related class; `$parent->address` is an instance of the related class; embedded models have `exists = true`; `with(['lines', 'address'])` marks both relations loaded and returns the same models. |
| Casts | `integer`, `float`, `boolean`, `datetime` and `array` casts of embedded models (`EmbedsMany` and `EmbedsOne`) give the same values; casts of the parent apply as usual. |
| Ids | `create()` on the relation gives each embedded model an `_id` stored as an `ObjectId`; `getKey()` and `id` return its 24-hex string, the same after a reload. |
| Stored document | the BSON types of the whole stored document (parent, list, embedded document, dates as `UTCDateTime`) are the same; the list stays a BSON array after removals. |
| Writes of an embedded model | `$line->save()` on a loaded embedded model updates its copy in the parent document. |
| Collection API | `$parent->lines()->where(...)`, `->count()`, `->find($key)` and `pluck()` give the same results. |
| Queries | `where('lines.sku', ...)` and `where('address.city', ...)` on the parent. |
| Serialization | `toArray()` of the parent and of an embedded model have the same keys. |

## Not supported on the package relations

| API | Native | Package | Why |
| --- | --- | --- | --- |
| `withCount()`, `withSum()`, `withMax()` and the other relation aggregates on an embedded relation | supported | `LogicException: EmbedsMany is not supported for relation aggregates.` (and `EmbedsOne`) | laravel-mongodb gates them with `instanceof MongoDB\Laravel\Relations\EmbedsOneOrMany`. Aggregates on referenced relations (`hasMany`) are the same on both. |
| `getParentRelation()` type | `MongoDB\Laravel\Relations\EmbedsMany` | the package's `EmbedsMany` | code that type-hints the laravel-mongodb relation classes does not accept the package relations. |
| Upstream fixes inside the laravel-mongodb relation classes | inherited | not inherited | the package relations are a separate implementation (roadmap D-adapter). |

## Copies written by the target sync

The mini models the target sync writes on a target (`EmbedsMany` / `EmbedsOne` with `has-target`) are identified by `ref_id`, not by an `_id`. A native (or package) embedded relation over such a list reads them as models whose `getKey()` is `null`: they cannot be found, updated or deleted by key through the relation. Change them through the sync (`storeWithSync()` / `updateWithSync()` of the source, `SyncTargetJob`) or with `updateRelationWithSync()` / `removeRelationWithSync()`.

## Upgrading a relation to the native classes

Not done: making the package relations extend the laravel-mongodb ones is the D-adapter proposal of the [roadmap](../compatibility/roadmap.md#d-adapter-embedded-relation-classes-p2); it changes the class hierarchy and the embedded `increment()` events, so it needs its own release notes.
