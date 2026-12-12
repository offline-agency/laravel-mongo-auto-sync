# Getting started

This page explains the concepts and the shortest path to a working sync. The complete, executable example (models, request payloads and the stored documents) is the quickstart of the [README](../../README.md); this documentation uses the same models: `Post`, `Tag`, `MiniPost`, `MiniTag`.

## Concepts

| Term | Meaning |
| --- | --- |
| **Source** | The model you write with `storeWithSync()` / `updateWithSync()` / `destroyWithSync()`, for example a `Post`. |
| **Embedded relationship** | A relationship stored inside the source document (`EmbedsOne` / `EmbedsMany`), declared in the model's `$mongoRelation`. A post embeds its `tags`. |
| **Mini model** | The embedded copy: a small model extending `DefaultMini`, keyed by `ref_id` (the `_id` of the document it copies), whose `$items` list the copied fields. `MiniTag` is the copy of a tag stored in a post. |
| **Target** | The document a relationship points to (`modelTarget`). The tags of a post are its targets. |
| **Inverse** | The relationship on the target that holds the copy of the source (`methodOnTarget`, filled with `modelOnTarget`). Each tag embeds a `MiniPost` in its `posts`. |
| **Target sync** | Writing, updating or removing the copy of the source on each target. It runs inside the call (synchronous, the default) or in a queued `SyncTargetJob` (background). |

Only one level is synchronised: when a post changes, the `MiniPost` copies on its tags are updated, but documents that embed a copy of those tags are not (nested targets, level > 1, are not synchronised on either path).

## Five steps

1. **Install** the package and configure a MongoDB connection named `mongodb`: [installation.md](installation.md).
2. **Declare the models**: each side extends `MDModel` and declares `$items` and `$mongoRelation`; each copy extends `DefaultMini`. See [embedded-relationships.md](embedded-relationships.md).

   ```php
   use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

   class Post extends MDModel
   {
       protected $items = ['title' => [], 'body' => []];

       protected $mongoRelation = [
           'tags' => [
               'type' => 'EmbedsMany',
               'model' => MiniTag::class,          // the copy of a tag stored in the post
               'modelTarget' => Tag::class,        // the other side
               'methodOnTarget' => 'posts',        // the inverse relationship on Tag
               'modelOnTarget' => MiniPost::class, // the copy of this post stored in the tag
           ],
       ];

       public function tags()
       {
           return $this->embedsMany(MiniTag::class);
       }
   }
   ```

3. **Check the configuration**: `php artisan mongo-sync:check-config` exits with code 1 when a relationship is incomplete ([console-commands.md](console-commands.md)).
4. **Write through the sync methods** in your controllers:

   ```php
   $tag  = (new Tag)->storeWithSync($request);              // POST /tags
   $post = (new Post)->storeWithSync($request);             // POST /posts
   $post = Post::findOrFail($id)->updateWithSync($request); // PUT /posts/{id}
   $post->destroyWithSync();                                // DELETE /posts/{id}
   ```

   A relationship is sent as a JSON string: `"tags": "[{\"ref_id\": \"<tag id>\", \"name\": \"Laravel\", \"slug\": \"laravel\"}]"`. A full request carries every relationship declared in `$mongoRelation` (`null`, `""` or `"[]"` for an empty one).
5. **Choose the sync mode**: synchronous by default; set `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true` and run a queue worker to move target writes to the queue ([sync-modes.md](sync-modes.md), [queue-workers.md](queue-workers.md)).

A plain `save()` / `delete()` does not touch the targets in synchronous mode: use the `*WithSync` methods for every write that must reach the targets.

## Next

- What exactly is copied, and when: [inverse-sync.md](inverse-sync.md).
- Atomic writes across source and targets: [transactions.md](transactions.md).
- Guarantees under concurrency and failures: [consistency.md](consistency.md).
