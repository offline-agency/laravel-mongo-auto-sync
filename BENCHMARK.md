# Benchmarks

`mongo-sync:benchmark` is a **CRUD diagnostic**: it times insert, a batched read, update and delete of documents it creates and removes, on your application and your server. It is not the comparative benchmark: the reproducible MongoDB vs SQL comparison (scripts and raw results) lives in [offline-agency/laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog).

```bash
php artisan mongo-sync:benchmark "App\Models\Article" 1000 --payload=1024
```

What the report means (since the Unreleased version after 4.1.0):

- The documents hold only what the model sets on `save()` (usually `_id` and timestamps) unless `--payload=<bytes>` (0 - 1048576) adds a `benchmark_payload` filler field of that size; the first line states which.
- Each row reports the number of operations it timed, the total and the average per operation. Insert, Update and Delete are one operation per document. **Read is batched**: one query per chunk of up to 250 documents, so its operation count is the number of queries and its average is per query (before, the read total was divided by the number of documents, which understated the cost of a query).

It creates `count` documents with `save()`, reads, touches and deletes only those, and removes them at the end (also when an operation fails); existing documents are never read or changed. Since 4.1 its documents are identified by the exact `_id` of its successful insert commands: reads use the model's query plus that `_id`, the update and delete of an `MDModel` are pinned to it, and the final cleanup deletes by that `_id` only. Only the document each `save()` inserted counts: a document that a model listener or observer inserts into the same collection is never read, written or removed. Inside an active MongoDB transaction the final cleanup runs in the transaction's session. On a `SoftDeletes` model the measured delete is the model's own soft delete, and the final cleanup physically removes the inserted documents (trashed ones included). The model must be stored in MongoDB and keyed by its document `_id` (`id` / `_id`): a model keyed by another field (for example a code that repeats across tenants) is refused with exit code 1, because its own update and delete select by that key. On a connection with a table `prefix` the documents are recorded on the prefixed collection. If the run cannot record the `_id` of every document it saved, it exits with code 1, reports no benchmark and names the collection where the unidentified documents are left. It runs only in the `local` and `testing` environments unless `--force` is passed.

## Comparison MongoDB vs MySQL

This section is a placeholder for your own benchmark results.

| Operation | MongoDB (ms) | MySQL (ms) | Notes |
|-----------|--------------|------------|-------|
| Insert    |              |            |       |
| Read      |              |            |       |
| Update    |              |            |       |
| Delete    |              |            |       |

## Examples

### Write Heavy
MongoDB tends to be faster for write-heavy operations involving nested documents due to denormalization (single document write vs multiple table inserts).

### Read Heavy
Reads are extremely fast in MongoDB when fetching a document with all its related data embedded (no joins).

