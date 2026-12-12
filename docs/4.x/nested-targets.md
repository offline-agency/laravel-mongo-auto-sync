# Declared nested targets (F10)

Status: **experimental, opt-in** (not covered by SemVer until it is declared stable). Off by default: a relationship
without `nestedTargets` behaves exactly as in 4.1, and a relationship that declares them is rejected with
`InvalidConfigurationException` while the flag is off.

## What it does

Up to 4.1 the copy of a source is kept at one place of each target: the top-level field `methodOnTarget`. Copies
that an application stores deeper inside the target (a list of sections that each lists articles, a `meta` object
with a featured article) are never refreshed: they stay stale after an update and stay behind after a delete.

A relationship can now declare, besides `methodOnTarget`, the paths of the target where copies of the source are
also kept:

<!-- docs-check:skip-php -->
```php
protected $mongoRelation = [
    'categories' => [
        'type' => 'EmbedsMany',
        'model' => MiniCategory::class,
        'modelTarget' => Category::class,
        'methodOnTarget' => 'articles',
        'modelOnTarget' => MiniArticle::class,
        'typeOnTarget' => 'EmbedsMany',
        'nestedTargets' => ['sections.articles', 'sections.lead', 'meta.pick', 'sections.rows.articles'],
    ],
];
```

<!-- docs-check:skip-php -->
```php
// config/laravel-mongo-auto-sync.php
'nested_targets' => [
    'enabled' => (bool) env('MONGO_AUTO_SYNC_NESTED_TARGETS', false),
    'max_depth' => 3,      // segments per path
    'max_targets' => 500,  // target documents one write may reach
],
```

## Path validation (before anything is written)

A path is checked by `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` before the source is saved, by the
background job before it writes, and by `mongo-sync:check-config`:

- segments are separated by `.` and contain only letters, digits and `_`: no `$`, no operator, no positional
  (`$[]`, `$[x]`) or numeric segment, no empty segment;
- at most `nested_targets.max_depth` segments (default 3);
- each segment is an `EmbedsOne` / `EmbedsMany` relationship declared in the `$mongoRelation` of the model reached
  so far, starting from `modelTarget` (the intermediate embedded models must declare their own embedded
  relationships, with `'has-target' => false`); the last one embeds `modelOnTarget` (or a subclass);
- the walk is identified by `(class, relationship, related class)`, starting with `(source class, relationship,
  modelTarget)`: reaching the same identity twice (a model that embeds itself, `sections.children.children`) is
  rejected as a cycle;
- a path equal to `methodOnTarget`, a repeated path, an empty list or a non-list are rejected.

## Behaviour

The package **never decides where a nested copy goes**: placing a copy inside a section is the application's write.
The package keeps the copies already stored at a declared path in sync with the source:

| Operation | Nested copies |
| --- | --- |
| create (`storeWithSync()`) | nothing is placed; only `methodOnTarget` receives the copy, as before |
| update | every copy of the source at the path is replaced in place by the fresh mini model |
| move (the source stops referencing a target) | its copies at the paths are removed from that target (`$pull` from a list, `null` for a single copy), also for an `EmbedsOne` relationship or target |
| delete (`destroyWithSync()`) | its copies at the paths are removed from the targets it references |

- Writes are single `updateMany` commands per chunk of targets with filtered positional operators
  (`sections.$[n0].articles.$[c]` with `arrayFilters`): order, duplicates (each duplicate is refreshed), copies of
  other sources and sibling fields are preserved. Every list on the way only matches elements that hold a copy of
  the source, so a list that is `null` or missing, or an element without a copy, is never written. `updated_at` of
  the target is set as for the top-level copy.
- The targets are the ones the source references, selected as the top-level copy is (`TargetWriter::find()`: global
  scopes of the target model, exact `_id`, tenant context), and the write filters by the same scope conditions and
  filter options (`session`, `collation`, `let`). A target outside its scope is not written. A target that leaves its
  scope between the lookup and the write is skipped silently (it cannot be told apart from a target that holds no
  copy; there is no `ConstrainedWriteMissedException` for nested copies).
- Fan-out budget: when the number of distinct targets a write would reach (upserted plus cleaned, or the stored
  references for a delete) exceeds `max_targets`, `NestedTargetBudgetExceededException` is thrown before the source
  is saved (synchronous path) or before the job writes anything (background path).
- Background sync: `NestedTargetSyncJob` is queued next to `SyncTargetJob` for a relation that declares
  `nestedTargets`. It reloads the stored source, like `SyncTargetJob`, so a stale job never re-adds a removed
  reference. The mini model is built from the stored source: `target_additional_data` is not applied to nested
  copies on this path.
- Transactions: with `'transaction' => true` the nested writes join the transaction of the operation.

## Not supported (and why it is experimental)

- Placement of new nested copies (create), recursive propagation to the targets of the target (Category → Menu):
  out of scope. Copies are refreshed only where the source declares them.
- Atomicity: the top-level copy and each nested path are separate commands; without `'transaction' => true` a
  failure between them leaves some copies stale (repair with a new `updateWithSync()`; `mongo-sync:analyse` does not
  inspect nested copies yet).
- The legacy `processOneEmbeddedRelationship()` and `updateRelationWithSync()` / `removeRelationWithSync()` do not
  write nested copies.
- Queryable Encryption targets: nested paths use `updateMany` with `arrayFilters`; they are not tested against an
  encrypted collection.

## Tests

`tests/Nested/NestedTargetsTest.php` (real MongoDB, raw documents asserted): 1/2/3 levels with mixed
`EmbedsOne` / `EmbedsMany`, order and duplicates preserved, null/missing lists, create, update, move and delete on
both the synchronous and the background path, `EmbedsOne` source relationship, target scope, invalid paths, depth
limit, cycle, fan-out budget, disabled flag, transaction, `mongo-sync:check-config`.
