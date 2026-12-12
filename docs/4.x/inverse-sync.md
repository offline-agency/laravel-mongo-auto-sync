# Inverse sync: what is written on the targets

For every relationship with a target (`has-target` not `false`), the sync methods keep a copy of the source (an instance of `modelOnTarget`) in the inverse relationship (`methodOnTarget`) of each target document. Sources: `src/Traits/RelationshipMongoTrait.php`, `src/Relationships/TargetWriter.php`, `src/Traits/ModelAdditionalMethod.php`.

With the running example, `Post::tags` points to `Tag`, and every tag holds a `MiniPost` copy of each of its posts in `Tag::posts`.

## When

| Call | Synchronous mode (default) | Background mode |
| --- | --- | --- |
| `storeWithSync()` | the copy is added to every referenced target | a `SyncTargetJob` per relationship does it |
| `updateWithSync()` | the copy is replaced on every referenced target; targets no longer referenced lose it (only when the inverse is `EmbedsMany`) | same, and `EmbedsOne` inverses are cleaned too |
| `destroyWithSync()` | the copy is removed from `EmbedsMany` inverses only | removed from `EmbedsMany` and `EmbedsOne` inverses |
| plain `save()` / `delete()` | nothing | a job when references or fields changed (observer `src/Observers/MongoAutoSyncObserver.php`) |

Order inside one synchronous call: validation of the whole request, one save of the source, then the target writes, then the referenced children. A `saving` / `creating` / `updating` listener that returns `false` cancels everything: no target is written. Details of each mode: [sync-modes.md](sync-modes.md).

A relationship that the request omits (partial request, or `missing_relationships = keep`) is not changed on the source, but its targets still receive the updated copy. The synchronous path rewrites the copy on **every** referenced target at each call, whether or not a copied field changed; the background path dispatches no job when nothing changed ([performance.md](performance.md)).

## What the copy contains

The copy is built from the items of `modelOnTarget` (`MiniPost::$items`), one value per item:

1. `ref_id`: the `_id` of the source (its hexadecimal string for an `ObjectId`; an integer key stays an integer).
2. If the 4th argument of the call, `$target_additional_data`, holds `[MiniPost::class => ['<item>' => value]]`: that value.
3. Synchronous path: the request value, when the call wrote that field on the source (a non-editable field on update is not written, so its **stored** value is copied).
4. Otherwise the value stored on the source.

The background job rebuilds the copy from the **stored** source when it runs, plus the `target_additional_data` values of its call for the items of the mini model (nothing else of the request is queued).

```php
// the tags receive a MiniPost whose title differs from the post's own title
$post = (new Post)->storeWithSync($request, [], [], [
    MiniPost::class => ['title' => 'Hello MongoDB (short)'],
]);
```

The item options `is-ml`, `is-md`, `is-carbon-date` and `is-array` of the mini model shape the copied values ([embedded-relationships.md](embedded-relationships.md#items-the-plain-fields)).

## How targets are written

- **Lookup**: targets are read through the target model's query, global scopes included (tenant, soft deletes, collation). A `ref_id` with no target document (or outside the scope) is skipped: the package never creates a target.
- **Atomic updates**: each write is a MongoDB update filtered by the stored `_id` of the selected targets and the conditions of their global scopes (`$pull` / `$set`; an `EmbedsMany` upsert is one pipeline update that replaces the copy of the source). Writes of different sources on the same target do not overwrite each other.
- **No model events on targets**: the target models are not saved, so their `saving` / `saved` events and observers do not fire; `updated_at` is refreshed.
- **Scope changes**: a target that leaves its global scope between the lookup and the write raises `ConstrainedWriteMissedException` ([error-handling.md](error-handling.md)).
- **Chunks**: up to 250 ids (512 KiB of ids) per command; atomic across chunks only with `'transaction' => true` ([transactions.md](transactions.md)).
- **Connection**: targets are written on the source's connection or tenant database, unless the target model declares its own connection ([multi-tenancy.md](multi-tenancy.md)).

## Writing a copy by hand

On a **target** instance, two methods write one copy with the same rules (scopes, exact `_id`, atomic update):

```php
$tag->updateRelationWithSync($miniPost, 'posts', false, true);   // upsert a MiniPost into $tag->posts
$tag->removeRelationWithSync('posts', $post->id, false, true);   // remove the copy of $post
```

The last two arguments say whether the inverse is `EmbedsOne` and `EmbedsMany`.

## Not synchronised

- Nested targets (level > 1), on either path.
- Writes made outside the package (raw queries, `Model::query()->update()`, other services).
- Plain `save()` / `delete()` in synchronous mode.

Repair drift with `mongo-sync:analyse --fix` or `mongo-sync:sync-collection` ([console-commands.md](console-commands.md)).
