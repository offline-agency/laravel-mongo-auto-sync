# Transactions

Without a transaction, one `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` is several MongoDB writes (the source, each chunk of targets, each referenced child): a failure in the middle leaves the earlier writes in place. The `transaction` option makes them one MongoDB transaction. Source: `MainMongoTrait::withTransactionOption()` in `src/Traits/MainMongoTrait.php`.

## Requirements

MongoDB transactions need a **replica set or a sharded cluster**. On a standalone server the server's error is thrown and nothing is written: there is no silent fallback to non-atomic writes. A single-node replica set is enough for development (the CI job `Replica set / Mongo 8.0 / transactions` of `.github/workflows/build-ci.yml` starts one this way):

```bash
docker run -d --name mongo-rs -p 27018:27018 mongo:8.0 --replSet rs0 --port 27018 --bind_ip_all
docker exec mongo-rs mongosh --port 27018 --quiet --eval 'rs.initiate({_id:"rs0",members:[{_id:0,host:"127.0.0.1:27018"}]})'
```

The model's connection must be a laravel-mongodb connection (otherwise `InvalidConfigurationException: The transaction option needs a MongoDB connection.`).

## The option

```php
$post = (new Post)->storeWithSync($request, [], ['transaction' => true]);
$post = $post->updateWithSync($request, [], ['transaction' => true]);
$post->destroyWithSync(true, ['transaction' => true]);
```

| Behaviour | Detail |
| --- | --- |
| Value | a boolean, default `false`; anything else throws `InvalidConfigurationException` |
| Scope | the source, its referenced children and the **synchronous** target writes on the model's connection commit or roll back together |
| Caller's transaction | inside a transaction already open on the connection (`DB::connection('mongodb')->transaction(...)`), the call joins it instead of opening another |
| Transient errors | a `TransientTransactionError` (for example a write conflict) retries the whole call, up to 3 attempts, each from the state the model had before the first |
| Cancelled save | a `saving` / `creating` / `updating` listener returning `false` aborts the transaction the call opened (no retry); inside your own transaction, you decide whether to commit |
| Background jobs | a `SyncTargetJob` dispatched inside the transaction is queued at commit and dropped on rollback (`ShouldQueueAfterCommit`) |

Your own transaction works too:

```php
use Illuminate\Support\Facades\DB;

DB::connection('mongodb')->transaction(function () use ($request, $post) {
    $post->updateWithSync($request);
    // other writes on the same connection
});
```

## What is not atomic, even with the option

- Writes on **another connection** (a target model that declares its own connection, a tenant database reached through another connection).
- **Background sync**: the job runs after the commit, in its own process. The source commit and the target writes are separate (eventual consistency).
- A failed `transaction()` of **your own**: laravel-mongodb does not report it to Laravel, so a job registered in it runs at the next commit on the connection. The job re-reads the stored source, so it leaves the targets as the rolled-back write found them. The `transaction` option rolls such a transaction back itself.

## When the option matters

- Fan-out larger than one chunk (250 targets): chunks are atomic together only in a transaction.
- `ConstrainedWriteMissedException` on a target after the source was saved: without a transaction the source and the other targets stay written.
- Referenced relations with `limit` / `skip`: the window check and the child write are consistent only in a transaction.
- Target collections with Queryable Encryption: the `EmbedsMany` copy is replaced in several single-document steps.
- An embedded mini model with relationships of its own, written before a top-level save that a listener cancels.

A transaction adds the commit round trip and keeps its writes pending until the commit: a long call (large fan-out, many children) raises the chance of write conflicts with concurrent requests, each of which retries the whole call. Keep transactional calls small, and skip the option where a later repair (`mongo-sync:analyse --fix`) is acceptable.
