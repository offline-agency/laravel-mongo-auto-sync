# Referenced relationships (`HasOne` / `HasMany`)

Besides embedded copies, `storeWithSync()` / `updateWithSync()` can write **referenced children**: separate documents that hold the parent's key in a foreign key. The full reference (payload table, concurrency, revisions, client ids, lifecycle, ids and local keys) is [../referenced-relationships.md](../referenced-relationships.md); this page is the summary. Sources: `src/Relationships/ReferencedWritePlanner.php`, `src/Traits/RelationshipMongoTrait.php`.

## Declaration

```php
class Author extends MDModel
{
    protected $mongoRelation = [
        'books' => [
            'type' => 'HasMany',            // or 'HasOne'
            'model' => Book::class,         // an MDModel keyed by _id
            'has-target' => false,          // referenced children have no copy on a target
            'foreignKey' => 'author_id',    // required
            'onParentDelete' => 'retain',   // optional: 'retain' or 'delete'
            'clientIds' => true,            // optional: new children may carry a client-chosen ObjectId
        ],
    ];

    public function books()
    {
        return $this->hasMany(Book::class, 'author_id');   // must match model and foreignKey (and localKey)
    }
}
```

Optional key `localKey` (default `id`) must match the relation method's local key.

## Payload

The relationship is a JSON string, as for embedded relationships:

- a document without `id` creates a child (the foreign key is set by the package);
- a document with the `id` of a child the parent holds updates it through the child's own `updateWithSync()`;
- children the parent holds and the payload leaves out are deleted (`HasMany`); a `HasOne` document without `id` replaces the current child;
- an unknown id, another parent's child, a duplicate, a field that is not writable, more than one document in a `HasOne`: `InvalidRequestException`, before the parent or any child is written.

## Guarantees in one line each

- **Validation before writing**: ownership, ids, fields, cardinality and each child's own full request are checked with reads only.
- **Ownership enforced by the write**: a child that changed owner meanwhile is not written (`ReferencedConflictException`, no `updated` event).
- **Optimistic concurrency**: send back `_sync_revision` to make a child write conditional.
- **Idempotent retries** with `'clientIds' => true`.
- **Atomicity** only with `'transaction' => true` ([transactions.md](transactions.md)).
- **Lifecycle**: `destroyWithSync()` deletes children only with `'onParentDelete' => 'delete'` (or, without the key, when the relationship has a target).

Only `HasOne` / `HasMany` with a foreign key on the child are supported; `BelongsTo`, `BelongsToMany` and morph relations are not. `mongo-sync:analyse` reports referenced relations with a target as unsupported.
