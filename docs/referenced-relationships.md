# Referenced relationships (`HasOne` / `HasMany`)

`storeWithSync()` and `updateWithSync()` can write the children of a referenced relationship: separate documents that hold the parent's key in a foreign key. The example below is executed by `tests/Referenced/ExampleTest.php`.

## Configuration

```php
class Author extends MDModel
{
    protected $items = ['name' => []];

    protected $mongoRelation = [
        'books' => [
            'type' => 'HasMany',
            'model' => Book::class,
            'has-target' => false,          // referenced children have no mini model on a target
            'foreignKey' => 'author_id',    // required: the only source of the foreign key
            'onParentDelete' => 'retain',   // optional: 'retain' or 'delete', see "Lifecycle"
            'clientIds' => true,            // optional (default false): new children may carry an id, see "Retries"
        ],
        'profile' => [
            'type' => 'HasOne',
            'model' => Profile::class,
            'has-target' => false,
            'foreignKey' => 'author_id',
        ],
    ];

    public function books()
    {
        return $this->hasMany(Book::class, 'author_id');   // must match model and foreignKey
    }

    public function profile()
    {
        return $this->hasOne(Profile::class, 'author_id');
    }
}

class Book extends MDModel
{
    protected $items = ['title' => []];
}
```

`Profile` is declared like `Book` (an `MDModel` with its own `$items`, here `['bio' => []]`).

Rules for the child model and the relation method:

- The child model must extend `MDModel` and be keyed by its document `_id` (`$primaryKey` `_id`, or `id`, laravel-mongodb's alias of `_id`).
- The relation method must be a `hasOne` / `hasMany` of the configured model on the configured `foreignKey` and `localKey` (default `id`), otherwise `InvalidConfigurationException` is thrown.
- A child model with another primary key (for example a string `code`) is rejected before anything is read or written: by `storeWithSync()` / `updateWithSync()` when the relationship is in the request, and by `destroyWithSync()` when its `onParentDelete` deletes the children (checked for every such relationship before the first child is deleted; `destroyWithSync(false)` deletes the parent only and does not check). 4.0 did not support such models either: their updates failed with a `ReferencedConflictException`. Since 4.1.

What the relation method defines (since 4.1; 4.0 honoured the extra conditions only, see [UPGRADE-4.1.md](../UPGRADE-4.1.md#5-referenced-relationships-hasone--hasmany)):

- Everything written in the relation method is part of the relation: extra conditions (`->where('status', 'active')`), the sort, `limit` / `skip` and the query options `collation` and `let` (for an `$expr` condition). Paging set through `options(['skip' => ..., 'limit' => ..., 'sort' => ...])` or added by the child model's global scopes is part of the window as well.
- A child the relation does not hold (excluded by a condition, or outside the window of a `limit` / `skip`) is never updated, deleted or adopted through the payload.
- The options are carried to the reads and to the constrained update/delete of the children, so relations with `$expr` + `let` or a collation can be written.
- The child model's global scopes are applied once; Eloquent `afterQuery()` callbacks they register are ignored when the children are read, as Eloquent's own reads ignore them.
- The preflight of an update reads only the children the payload names, unless the child model may reshape what `get()` returns (an Eloquent builder other than the package's, a query builder other than laravel-mongodb's, or its own `newCollection()`): then it reads the whole relation, as the write does, so both see the same children.

## Writing children

```php
$author = (new Author)->storeWithSync(new Request, [
    'name' => 'Ada',
    'books' => json_encode([['title' => 'Notes'], ['title' => 'Sketches']]),   // no id: created
    'profile' => json_encode([['bio' => 'Mathematician']]),
]);

$notes = $author->books->firstWhere('title', 'Notes');

$author->updateWithSync(new Request, [
    'name' => 'Ada',
    'books' => json_encode([
        ['id' => $notes->id, 'title' => 'Notes, 2nd edition'],   // an id of one of this author's books: updated
        ['title' => 'Letters'],                                 // no id: created
    ]),                                                         // 'Sketches' is left out: deleted
    'profile' => json_encode([['id' => $author->profile->id, 'bio' => 'Mathematician and writer']]),
]);
```

| Payload document | Result |
| --- | --- |
| no `id` / `_id` | a new child, with the foreign key set to the parent's key |
| `id` (or `_id`) of a child that the parent holds through the relation | that child is updated through its own `updateWithSync()` |
| `id` of another parent's child, or an unknown `id` | `InvalidRequestException: Referenced document not found in relationship 'books'.` (the same message for both: the response does not reveal whether the id exists) |
| with `'clientIds' => true`: an unknown `id` (an ObjectId string) | a new child with that id; an id another document holds: `ReferencedConflictException ... its id is already in use`, see "Retries" |
| `_sync_revision` next to the `id` of an existing child | the child is written only if it is still at that revision, see "Concurrency" |
| an `id` while the parent is being created | rejected as above: a new parent holds no child, existing documents are never adopted |
| the same child twice, or `id` and `_id` naming different children | `InvalidRequestException: Duplicate referenced document ...` |
| a field that is not an item or a relationship of the child, or the foreign key | `InvalidRequestException: Field 'x' is not writable ...` |
| more than one document in a `HasOne` | `InvalidRequestException: Relationship 'profile' holds at most one document.` |
| a `HasOne` that already holds several stored documents (legacy data) | `ReferencedConflictException`, nothing written: resolve the duplicates first. Since 4.1 the documents are counted on the relation as declared: a `HasOne` with `limit(1)` holds one document, duplicates outside it are not a conflict |
| a child whose own full request would be invalid (an item or a relationship key of the child missing, a malformed nested payload) | the child's `InvalidRequestException`, before anything is written |
| `null` | no document (an empty `HasOne`) |

Children that the parent holds and the payload leaves out are deleted (`HasMany`); a `HasOne` document without `id` replaces the current child. A partial request (`request_type => partial`) without the relationship key leaves the children untouched; a full request must carry every relationship key (#55).

Editability is the child's own contract: an item that is not editable on update is ignored by the child's `updateWithSync()`, as for any other model.

## Validation before writing

For top-level relationships, the whole payload of every referenced relationship is validated **before the parent or any child is written**: ownership, ids, duplicates, writable fields, cardinality and each child's own full-request contract (its items and relationship keys, nested referenced relationships included) are checked with reads only. When the relationships are written, the plan is rebuilt from fresh reads, so a validation result is never replayed on changed data.

## Concurrency

### Ownership is enforced by the write itself

A child can change owner between the plan and the write (another request re-parents it). Every update and delete of a child carries the relation's conditions (foreign key, local key, extra wheres) and (since 4.1) its filter options (`collation`, `let`) and the conditions of the child model's global scopes in the query itself (`MDModel::withWriteConstraint()`), and that query must match the child: when it matches nothing, the write is aborted **before** Eloquent's "after" events (`updated`, `deleted`, `trashed`) fire. A check right before the write only fails earlier.

Since 4.1 a string child id is matched exactly (an anchored regular expression next to the `_id` filter), in the write and in the ownership checks: a case-insensitive collation of the relation never extends them to another child whose id differs only by case. The other conditions of the relation still compare with its collation.

| Race | Result |
| --- | --- |
| a child to **update** changed owner | `ReferencedConflictException`; that child is not written and no `updated` event fires. Children written before it in the same request stay written, unless the call runs in a transaction (see below). |
| a child to **update** left the child model's global scope (since 4.1) | the same `ReferencedConflictException` ("changed owner"): the scope's conditions are part of the write filter |
| a child to **delete** (left out of the payload) changed owner | skipped: it is no longer this parent's child; no `deleted` / `trashed` event fires |
| `destroyWithSync()` with `onParentDelete = delete` | deletes the children owned when it runs, read again through the relation (never a cached relation); one taken over meanwhile is skipped |
| a child to delete changes owner while its own lifecycle runs | a child is deleted with its own `destroyWithSync()`: its referenced children and its target copies are removed first, then its own constrained delete is skipped. The child keeps its document but loses them. |

`updating` / `deleting` / `saving` still fire before the query runs: they announce a write, they do not confirm it.

### Relations with a window (`limit` / `skip`)

Since 4.1. The window of a relation depends on all its children: adding an `_id` filter before the `limit` would change which children it holds. For a relation with `limit` / `skip`, the whole relation is read to decide membership, and the window is checked again by a read right before each child write; the write filter itself carries the conditions (foreign key, wheres, revision) and the filter options.

| Race | Result |
| --- | --- |
| a child to **update** left the window between the check and the write | `ReferencedConflictException` ("changed owner"), as for an ownership change |
| a child to **delete** left the window | skipped |

The window check and the write are two operations: without a transaction a concurrent change can still move a child out of the window between them (ownership by foreign key, conditions and revision stays atomic). Run the call with `'transaction' => true` to make them consistent.

### Cancelled operations

Since 4.1 the parent is saved once, before its target copies and its referenced children are written:

- a `saving` / `creating` / `updating` listener of the parent that returns `false` cancels the whole `storeWithSync()` / `updateWithSync()`: no child is created, updated or deleted and no target copy is written; the instance gets back the state it had before the call;
- a `deleting` listener of the parent that returns `false` cancels `destroyWithSync()`: no child is deleted (whatever `onParentDelete`) and no target copy is removed.

### Revisions: no lost update on the same child

Every referenced child carries a revision, `_sync_revision`:

- a child created through its parent starts at `1`;
- every package write of the child increments it atomically, in the same update: through the parent, or its own `updateWithSync()` / `save()`. Writes outside the package (raw queries, `Model::query()->update()`) do not;
- a document written before revisions existed counts as revision `0` and gets `1` on its next write through the parent.

The children a parent returns carry their revision. Send it back to make the write conditional:

```php
$author->updateWithSync(new Request, [
    'name' => 'Ada',
    'profile' => '[]',
    'books' => json_encode([
        ['id' => $notes->id, '_sync_revision' => $notes->_sync_revision, 'title' => 'Notes, 3rd edition'],
    ]),
]);
```

| Payload | Result |
| --- | --- |
| no `_sync_revision` | written whatever the current revision: the last write wins (the behaviour before revisions) |
| the child's current revision | written; the revision is incremented |
| an older revision | `ReferencedConflictException: A referenced document of relationship 'books' was changed by another request: reload it and retry.`, checked before anything is written |
| the revision changes between that check and the write | the same exception; the write matches nothing (the revision is part of its filter) and no `updated` event fires |
| not a non-negative integer | `InvalidRequestException: Invalid _sync_revision ...` |
| `_sync_revision` on a new child | ignored: a new child starts at `1` |

The revision is never set from a payload. Map the conflict to an HTTP 409 and let the client reload the parent.

### Retries: client ids

A child sent without an id gets a new one on every attempt, so a retried request creates it again. With `'clientIds' => true` on the relationship, a new child may carry an id chosen by the client (an ObjectId string, for example generated with `new ObjectId`):

| Payload | Result |
| --- | --- |
| an id the parent already holds | that child is updated: a retry finds the children the first attempt created |
| an id no document holds | a new child with that id |
| an id any other document holds (another parent's child, a soft-deleted document) | `ReferencedConflictException: A referenced document of relationship 'books' cannot be created: its id is already in use.`, before anything is written |
| a concurrent attempt inserts the same child first | its duplicate key is resolved: the request is applied as an update of that child if this parent holds it, otherwise rejected as above |
| an id that is not an ObjectId string | `InvalidRequestException: Invalid id in relationship 'books': expected an ObjectId string.` |

Trade-off: with `clientIds` the answer reveals whether a document with a given id exists. Without it, nothing changes: an unknown id is rejected with the same message as another parent's child.

Retrying `storeWithSync()` of a **new** parent creates another parent (its id is new), so its children's client ids are already in use: retry creation with an id for the parent too, or create the parent first and send the children with `updateWithSync()`.

## Failures and transactions

The preflight covers deterministic validation errors before anything is written. A database error, or a conflict above, while children are being written leaves the writes already done in place, unless the call runs in a transaction:

```php
$author->updateWithSync($request, [], ['transaction' => true]);
$author->destroyWithSync(true, ['transaction' => true]);
```

With `'transaction' => true` (default `false`) the call runs in one MongoDB transaction on the model's connection: the parent, its referenced children and the synchronous target writes on that connection are committed or rolled back together (tested on a replica set).

- Inside a transaction the caller already opened (`DB::connection('mongodb')->transaction(...)` or `beginTransaction()`), the call joins it instead of opening another one.
- A transient transaction error (`TransientTransactionError`, for example a write conflict) retries the whole call, up to 3 attempts, each from the state the model had before the first one.
- Transactions need a **replica set or a sharded cluster**. On a standalone server the server's error is thrown and nothing is written: there is no silent fallback to non-atomic writes.
- Writes to other connections (a target stored in another database) are not part of the transaction.
- Queued `SyncTargetJob`s dispatched inside the transaction are queued at the commit and dropped on rollback (`ShouldQueueAfterCommit`). A failed transaction of the option is rolled back by the package; in a failed `transaction()` of your own, laravel-mongodb lets the job run at the next commit, where it only finds the stored state (see UPGRADE-4.0.md).

## Lifecycle on `destroyWithSync()`

| `onParentDelete` | `destroyWithSync()` | `destroyWithSync(false)` |
| --- | --- | --- |
| not set (4.0 pre-release behaviour) | children deleted only when the relationship has a target, otherwise retained | retained |
| `'retain'` | retained | retained |
| `'delete'` | deleted (only the parent's own children) | retained |

Any other value throws `InvalidConfigurationException` before anything is deleted. There is no implicit cascade: set `'delete'` explicitly.

Since 4.1 the cascade runs after the last `deleting` listener of the parent accepted the delete, right before the delete query, while the parent still exists (also with `SoftDeletes`), so a child scope that requires its parent (`whereHas('parent')`) still finds the children.

A child is deleted with its own `destroyWithSync()` (also when the payload leaves it out): its referenced children follow their own `onParentDelete`, and its copies on targets are removed, on the synchronous and the background path.

## Ids and local keys

- Payload ids are strings. `"7"` names the child stored with the string `"7"` or with the integer `7` (imported data); when the parent owns both, the id is ambiguous and rejected (`InvalidRequestException`). Ids keep their BSON type everywhere else: `7` and `"7"` are two children.
- Since 4.1 a child stored with a 24-hex string `_id` (imported data) is updated and deleted through its parent with that exact `_id`: the write is not cast to the `ObjectId` of the same digits. A plain `save()` of such a document outside its parent is still cast by laravel-mongodb.
- A custom `localKey` cannot change once the parent is stored, and a new parent cannot take a value another parent, or existing children, already use (`InvalidRequestException`, before anything is written): either would move the relationship to other documents.

## Supported subset

Children are matched through the declared relation (all its conditions) with the child model's global scopes (a soft-deleted child is absent), on the parent's connection: a child model declared on the same connection as the parent model follows a parent stored on another connection or tenant database, see [tenancy.md](tenancy.md).

Only `HasOne` and `HasMany` written through `storeWithSync()` / `updateWithSync()` with a foreign key on the child. `BelongsTo`, `BelongsToMany` and morph relations are not supported. A referenced relationship declared on an embedded mini model is checked by the same rules when it is written, but not in the top-level preflight. Children are written one by one through their own `storeWithSync()` / `updateWithSync()`, so their Eloquent events fire.

Limits:
- relations with `limit` / `skip`: the window check before each child write is a separate read (see "Relations with a window"); without `'transaction' => true` it is not atomic with the write;
- an embedded mini model that declares relationships of its own is saved as a document of its own collection while it is built: when the top-level save is cancelled without `'transaction' => true`, that nested document stays written (with `'transaction' => true` the cancel aborts the transaction and rolls it back; in a transaction of your own, it stays if you commit);
- constrained child writes need an acknowledged write concern, as in 4.0: under `w=0` laravel-mongodb reports 0 documents written and the write throws `ConstrainedWriteMissedException`; a collated relation cannot be written with `w=0` at all (MongoDB refuses a collation on unacknowledged writes);
- a builder delete with filter options and a limit greater than 1 deletes every match, as laravel-mongodb's own delete does.
