# Benchmarks

Two different tools carry the word "benchmark". Only the first one compares storage designs.

| Tool | What it answers | Where |
| --- | --- | --- |
| `php artisan blog:benchmark` | How a blog (posts, categories, tags, users) behaves when stored five different ways: MySQL with Eloquent, MongoDB with referenced documents, MongoDB with this package (synchronous and background sync), and MongoDB with hand-written denormalization | the demo application [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog) |
| `php artisan mongo-sync:benchmark` | A CRUD diagnostic of one of **your** models on **your** server: timings of plain insert, read, update and delete of empty documents | this package ([console-commands.md](docs/4.x/console-commands.md#mongo-syncbenchmark)) |

## Comparative benchmark (MySQL vs MongoDB designs)

The comparison runs in [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog), so that every design stores the same data and answers the same pages. Embedding trades write cost for read cost; the benchmark measures both sides instead of assuming either.

A result is published here only if its run follows these rules:

- the same data set, the same scenarios and the same hardware for every design;
- MySQL gets the indexes a normal Eloquent application would have (foreign keys and the columns used in `where` / `orderBy`); MongoDB gets the equivalent indexes, `ref_id` of the embedded copies included;
- warm-up iterations are discarded; each scenario reports the distribution, not a single run;
- background sync is measured twice: the request alone, and the request plus the queue worker until the copies are consistent;
- the environment (versions, server topology, hardware) is recorded with every result.

<!-- benchmark-results:start -->
Benchmark results pending: run `php artisan blog:benchmark` in laravel-mongodb-blog and commit the JSON result under docs/benchmarks/.
<!-- benchmark-results:end -->

Results are published only from committed JSON files under `docs/benchmarks/` (schema, generation time, environment, scenarios): `tests/Docs/BenchmarkResultsTest.php` rejects any latency figure in the documentation that does not come from such a file.

### Reproduce it

1. Clone [laravel-mongodb-blog](https://github.com/offline-agency/laravel-mongodb-blog) and follow its README to start MySQL, MongoDB and a queue worker.
2. Seed the data set and run `php artisan blog:benchmark` (its README lists the scenarios and options).
3. Keep the JSON it writes together with the environment description; compare designs only within the same run.

## `mongo-sync:benchmark`: a diagnostic, not a comparison

```bash
php artisan mongo-sync:benchmark "App\Models\Article" 1000
```

What the report means (Unreleased, after 4.1.0):

- The documents hold only what the model sets on `save()` (usually `_id` and timestamps) unless `--payload=<bytes>` (0 - 1048576) adds a `benchmark_payload` filler field of that size; the first line states which.
- Each row reports the number of operations it timed, the total and the average per operation. Insert, Update and Delete are one operation per document. **Read is batched**: one query per chunk of up to 250 documents, so its operation count is the number of queries and its average is per query (4.1 divided the read total by the number of documents, which understated the cost of a query).

It creates `count` **empty** documents with `save()`, reads, touches and deletes only those, and removes them at the end (also when an operation fails). It does not call `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` and writes no relationship, so it does **not** measure target sync, and the reported read time is the total of the chunked reads divided by `count`. Use it to spot a slow server, connection or model listener, not to compare designs.

Safety: existing documents are never read or changed. Its documents are identified by the exact `_id` of its successful insert commands: reads use the model's query plus that `_id`, the update and delete of an `MDModel` are pinned to it, and the final cleanup deletes by that `_id` only. A document that a model listener or observer inserts into the same collection is never read, written or removed. Inside an active MongoDB transaction the final cleanup runs in the transaction's session. On a `SoftDeletes` model the measured delete is the model's own soft delete, and the final cleanup physically removes the inserted documents (trashed ones included). The model must be stored in MongoDB and keyed by its document `_id` (`id` / `_id`): a model keyed by another field is refused with exit code 1. On a connection with a table `prefix` the documents are recorded on the prefixed collection. If the run cannot record the `_id` of every document it saved, it exits with code 1, reports no benchmark and names the collection where the unidentified documents are left. It runs only in the `local` and `testing` environments unless `--force` is passed.

Guidance on the cost of sync for your own models (fan-out, document size, indexes): [docs/4.x/performance.md](docs/4.x/performance.md).
