# Benchmarks

You can use the provided command to benchmark your MongoDB models.

```bash
php artisan mongo-sync:benchmark "App\Models\Article" 1000
```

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

