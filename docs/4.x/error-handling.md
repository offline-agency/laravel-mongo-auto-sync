# Error handling

Every exception of the package extends `OfflineAgency\MongoAutoSync\Exceptions\MongoAutoSyncException` (itself an `Exception`), in `src/Exceptions/`. Catch the base class to handle only package errors.

```text
MongoAutoSyncException
├── InvalidRequestException
├── InvalidConfigurationException
├── InvalidRelationshipException
├── ModelNotFoundException
├── SyncContextException
└── ReferencedConflictException
    └── ConstrainedWriteMissedException
```

## When each one is thrown

### `InvalidRequestException`: the request is wrong

Thrown by `storeWithSync()` / `updateWithSync()`, almost always **before anything is written**:

- a full request without a relationship key (`Missing relationship '<method>' in the request.`) or without an item (`Error - '<key>' attribute not found in the request.`);
- a nested relationship key missing for an embedded document (`<method>-<nested>-<index>`);
- a relationship payload that is not a JSON string, not valid JSON, not a list or object, or whose items are not objects or `null`;
- a `ref_id` / `id` / `_id` that is not a plain id (an object, a list, an operator);
- a date that does not parse in an embedded document; an `is-carbon-date` value that is not a date string, a date or an integer timestamp in milliseconds; an `is-array` value that is a scalar;
- referenced relationships: unknown or foreign child id, duplicate child, field that is not writable, more than one document in a `HasOne`, invalid `_sync_revision`, ambiguous id, an id that is not an ObjectId string with `clientIds`, a change of a stored `localKey` (see [../referenced-relationships.md](../referenced-relationships.md));
- `getRandomRow()` with a count below 1 or above the number of documents.

Map it to HTTP 422.

### `InvalidConfigurationException`: a model or the config is wrong

- `$items`, `$mongoRelation` or a relationship entry that is not an array; an item option that is not an array, or a boolean option of another type;
- a relationship with a target but no `modelOnTarget`; an embedded document without one of the mini model's items (`Error - <key> attribute not found in relationship '<method>' of <class>.`);
- `missing_relationships` other than `throw` / `keep`; a `context_resolver` that is not a `SyncContextResolver` class; source and target that do not extend `MDModel`;
- the `transaction` or `sync_targets` option that is not a boolean; `transaction` on a non-MongoDB connection;
- a target model whose global scopes turn its query into an aggregation or a distinct (`groupBy`);
- referenced relationships: missing `foreignKey`, a relation method that does not match `model` / `foreignKey`, a child model that is not an `MDModel` or not keyed by `_id`, an invalid `onParentDelete` or `clientIds`;
- console commands: `model_path` not readable, an invalid relation found by `mongo-sync:check-config`.

Fix the code; do not retry.

### `InvalidRelationshipException`

A relationship with a target whose `type` is neither `EmbedsMany` nor `EmbedsOne` when the copies are built (`src/Traits/ModelAdditionalMethod.php`).

### `ModelNotFoundException`

Console commands `drop:collection` and `model-doc:generate`: no model with the given name in `model_path` or `other_models`. Not to be confused with Eloquent's `Illuminate\Database\Eloquent\ModelNotFoundException` (thrown by `findOrFail()`): the two classes share a short name, so check the `use` statement when you catch either. The sync methods never throw the package one.

### `SyncContextException`

The database context of a sync cannot be established safely: a queued job whose connection now points to another database, a tenant job without `context_resolver`, an unknown tenant, a 4.0 pre-release job while a resolver is configured, an invalid context in the payload. Nothing is written. See [multi-tenancy.md](multi-tenancy.md).

### `ReferencedConflictException`

The stored state does not allow a referenced write: a child changed owner while it was written, a `HasOne` holds several stored documents, a child was changed by another request (`_sync_revision` mismatch), a client id already in use. Map it to HTTP 409 and let the client reload.

### `ConstrainedWriteMissedException`

A subclass of `ReferencedConflictException`: a constrained write matched no document. Raised when a referenced child no longer satisfies its relation (owner, window, scope, revision) at write time, and since 4.1 when a **target** still exists but no longer matches its model's global scopes when its copy is written. On the synchronous path the source is already saved (unless `'transaction' => true`); on the background path the job fails and its retry skips the target. Also raised for every constrained child write under an unacknowledged write concern (`w=0`).

## Exceptions that are not the package's

| Exception | When |
| --- | --- |
| `InvalidArgumentException` | `MDModel::getRandom($size)` when the query returns fewer documents than requested; laravel-mongodb rejects an `id` / `_id` holding an operator |
| `LogicException` | `getRandomRow()` on a model whose query does not use the package's builder |
| `MongoDB\Driver\Exception\*` | server errors, for example a transaction on a standalone server or a document above 16 MB |
| `TypeError` | loosely typed arguments to the typed helpers and traits (since 4.0) |

## Patterns

```php
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Exceptions\ReferencedConflictException;

try {
    $post = Post::findOrFail($id)->updateWithSync($request, [], ['transaction' => true]);
} catch (InvalidRequestException $e) {
    abort(422, $e->getMessage());
} catch (ReferencedConflictException $e) {
    abort(409, $e->getMessage());
}
```

Messages never include the request payload (it may hold personal data), so they are safe to log. After a failed call without a transaction, reload the model: it keeps the attributes the call set.
