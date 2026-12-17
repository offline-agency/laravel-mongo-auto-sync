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
### v4.6.0, 1,000 articles

Source: [docs/benchmarks/v4.6.0-smoke.json](docs/benchmarks/v4.6.0-smoke.json), written by `php artisan blog:benchmark --profile=smoke --seed=42 --repeat=5 --durability=default` on 2026-12-16T23:52:51+00:00. Package v4.6.0 (0ffffd2), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), INTEL(R) XEON(R) PLATINUM 8573C; durability default.

**1,000 articles, 20 categories, 2 links per article** (10 warm-up + 100 measured samples x 5 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.82 / 1.01 ms | 0.95 / 1.12 ms | 0.46 / 0.58 ms | 0.46 / 0.58 ms | 0.49 / 0.58 ms |
| Article by primary key | 0.85 / 1.16 ms | 0.97 / 1.33 ms | 0.45 / 0.65 ms | 0.45 / 0.60 ms | 0.48 / 0.59 ms |
| Category page, first 10 | 1.70 / 2.20 ms | 1.47 / 1.91 ms | 1.03 / 1.31 ms | 1.03 / 1.32 ms | 1.09 / 1.35 ms |
| Date filter, page 3 | 1.06 / 1.36 ms | 1.39 / 1.69 ms | 0.85 / 1.09 ms | 0.86 / 1.06 ms | 0.90 / 1.07 ms |
| Article list, first 10 | 0.99 / 1.28 ms | 1.37 / 1.72 ms | 0.77 / 1.00 ms | 0.77 / 0.97 ms | 0.81 / 1.02 ms |
| Category detail, all its articles | 1.10 / 1.39 ms | 2.77 / 4.30 ms | 2.16 / 3.27 ms | 2.15 / 3.27 ms | 2.17 / 3.33 ms |
| Create article | 2.54 / 3.30 ms | 0.89 / 1.07 ms | 17.91 / 25.60 ms | 7.84 / 10.00 ms (28.02 ms) | 3.10 / 3.91 ms |
| Import a batch | 3.76 / 8.30 ms | 1.50 / 1.78 ms | 197.58 / 254.53 ms | 92.02 / 114.76 ms (182.28 ms) | 12.47 / 17.16 ms |
| Rename article | 1.39 / 2.04 ms | 0.52 / 0.61 ms | 14.23 / 20.92 ms | 3.43 / 3.96 ms (23.89 ms) | 2.04 / 2.71 ms |
| Move to another category | 1.16 / 1.74 ms | 0.62 / 0.73 ms | 23.28 / 35.72 ms | 8.34 / 11.02 ms (31.54 ms) | 2.97 / 3.87 ms |
| Bulk reschedule | 1.54 / 2.52 ms | 0.80 / 0.94 ms | 90.73 / 106.50 ms | 14.79 / 17.11 ms (107.25 ms) | 3.01 / 4.83 ms |
| Rename category | 1.21 / 2.64 ms | 0.48 / 0.59 ms | 26.62 / 43.66 ms | 8.59 / 13.52 ms (38.00 ms) | 4.61 / 7.49 ms |
| Delete article | 1.20 / 2.19 ms | 0.84 / 1.03 ms | 13.14 / 20.71 ms | 2.77 / 3.28 ms (23.60 ms) | 2.58 / 3.48 ms |
| Bulk delete | 1.52 / 2.34 ms | 1.11 / 1.33 ms | 59.30 / 105.63 ms | 14.13 / 16.72 ms (73.88 ms) | 5.49 / 10.79 ms |

### v4.6.0, 1,000 articles, MongoDB writes wait for the journal

Source: [docs/benchmarks/v4.6.0-smoke-journaled.json](docs/benchmarks/v4.6.0-smoke-journaled.json), written by `php artisan blog:benchmark --profile=smoke --seed=42 --repeat=5 --durability=journaled` on 2026-12-16T23:53:56+00:00. Package v4.6.0 (0ffffd2), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), INTEL(R) XEON(R) PLATINUM 8573C; durability journaled.

**1,000 articles, 20 categories, 2 links per article** (10 warm-up + 100 measured samples x 5 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.83 / 1.04 ms | 0.95 / 1.12 ms | 0.46 / 0.57 ms | 0.45 / 0.57 ms | 0.49 / 0.58 ms |
| Article by primary key | 0.83 / 1.03 ms | 0.92 / 1.07 ms | 0.43 / 0.54 ms | 0.43 / 0.54 ms | 0.45 / 0.56 ms |
| Category page, first 10 | 1.68 / 2.13 ms | 1.44 / 1.78 ms | 1.00 / 1.24 ms | 1.02 / 1.28 ms | 1.06 / 1.28 ms |
| Date filter, page 3 | 1.05 / 1.34 ms | 1.41 / 1.84 ms | 0.85 / 1.14 ms | 0.86 / 1.10 ms | 0.89 / 1.13 ms |
| Article list, first 10 | 0.97 / 1.21 ms | 1.31 / 1.54 ms | 0.75 / 0.94 ms | 0.76 / 0.93 ms | 0.78 / 0.98 ms |
| Category detail, all its articles | 1.07 / 1.34 ms | 2.74 / 4.30 ms | 2.14 / 3.22 ms | 2.13 / 3.20 ms | 2.16 / 3.25 ms |
| Create article | 2.45 / 2.98 ms | 1.34 / 1.75 ms | 19.39 / 29.99 ms | 8.68 / 11.62 ms (29.91 ms) | 4.18 / 5.67 ms |
| Import a batch | 3.55 / 4.40 ms | 2.13 / 2.45 ms | 209.91 / 272.01 ms | 101.06 / 124.60 ms (194.84 ms) | 16.45 / 23.84 ms |
| Rename article | 1.30 / 1.80 ms | 0.74 / 1.05 ms | 15.23 / 23.50 ms | 3.97 / 4.66 ms (25.84 ms) | 2.93 / 4.19 ms |
| Move to another category | 1.09 / 1.48 ms | 0.80 / 1.04 ms | 24.90 / 38.28 ms | 8.97 / 12.27 ms (34.00 ms) | 4.24 / 5.69 ms |
| Bulk reschedule | 1.48 / 1.93 ms | 1.03 / 1.36 ms | 95.67 / 113.88 ms | 17.36 / 20.75 ms (116.44 ms) | 3.63 / 6.02 ms |
| Rename category | 1.16 / 1.56 ms | 0.68 / 0.97 ms | 28.71 / 43.70 ms | 9.69 / 15.06 ms (41.52 ms) | 5.81 / 9.37 ms |
| Delete article | 1.16 / 1.51 ms | 1.09 / 1.37 ms | 14.02 / 21.90 ms | 3.17 / 3.76 ms (24.34 ms) | 3.43 / 4.94 ms |
| Bulk delete | 1.46 / 1.91 ms | 1.38 / 1.74 ms | 62.84 / 115.00 ms | 16.79 / 20.59 ms (81.40 ms) | 7.66 / 15.63 ms |

### v4.6.0, 10,000 articles

Source: [docs/benchmarks/v4.6.0-medium.json](docs/benchmarks/v4.6.0-medium.json), written by `php artisan blog:benchmark --profile=medium --seed=42 --repeat=5 --durability=default` on 2026-12-17T01:42:16+00:00. Package v4.6.0 (0ffffd2), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), AMD EPYC 9V74 80-Core Processor; durability default.

**10,000 articles, 200 categories, 2 links per article** (50 warm-up + 1000 measured samples x 5 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.75 / 0.97 ms | 0.81 / 0.94 ms | 0.41 / 0.49 ms | 0.41 / 0.49 ms | 0.41 / 0.48 ms |
| Article by primary key | 0.75 / 0.97 ms | 0.80 / 0.94 ms | 0.40 / 0.47 ms | 0.40 / 0.47 ms | 0.40 / 0.47 ms |
| Category page, first 10 | 1.77 / 2.26 ms | 1.32 / 1.57 ms | 0.89 / 1.04 ms | 0.89 / 1.03 ms | 0.90 / 1.06 ms |
| Date filter, page 3 | 1.03 / 1.42 ms | 1.29 / 1.59 ms | 0.77 / 0.94 ms | 0.77 / 0.93 ms | 0.78 / 0.95 ms |
| Article list, first 10 | 0.88 / 1.13 ms | 1.20 / 1.44 ms | 0.69 / 0.83 ms | 0.68 / 0.82 ms | 0.69 / 0.82 ms |
| Category detail, all its articles | 1.22 / 1.63 ms | 2.99 / 4.63 ms | 2.35 / 3.58 ms | 2.34 / 3.57 ms | 2.36 / 3.60 ms |
| Create article | 2.31 / 13.58 ms | 0.84 / 1.02 ms | 20.43 / 30.27 ms | 9.06 / 12.28 ms (29.02 ms) | 2.84 / 3.47 ms |
| Import a batch | 3.30 / 39.54 ms | 1.57 / 1.96 ms | 204.12 / 284.06 ms | 94.41 / 132.08 ms (178.38 ms) | 14.76 / 20.66 ms |
| Rename article | 1.29 / 12.69 ms | 0.47 / 0.60 ms | 15.31 / 24.01 ms | 3.27 / 3.80 ms (23.74 ms) | 1.73 / 2.40 ms |
| Move to another category | 1.18 / 11.11 ms | 0.56 / 0.70 ms | 25.60 / 38.98 ms | 9.25 / 12.35 ms (33.26 ms) | 2.69 / 3.46 ms |
| Bulk reschedule | 1.47 / 21.56 ms | 0.79 / 0.99 ms | 89.46 / 118.39 ms | 12.59 / 14.80 ms (101.45 ms) | 3.78 / 4.94 ms |
| Rename category | 1.22 / 16.72 ms | 0.45 / 0.57 ms | 31.51 / 52.32 ms | 10.07 / 16.64 ms (40.30 ms) | 4.51 / 7.31 ms |
| Delete article | 1.19 / 11.90 ms | 0.78 / 0.96 ms | 14.29 / 22.30 ms | 2.68 / 3.16 ms (22.96 ms) | 2.36 / 3.13 ms |
| Bulk delete | 1.44 / 16.40 ms | 1.04 / 1.27 ms | 58.80 / 108.62 ms | 12.11 / 14.32 ms (69.74 ms) | 5.81 / 11.02 ms |

### v4.6.0, 100,000 articles

Source: [docs/benchmarks/v4.6.0-large.json](docs/benchmarks/v4.6.0-large.json), written by `php artisan blog:benchmark --profile=large --seed=42 --repeat=1 --durability=default` on 2026-12-17T01:24:46+00:00. Package v4.6.0 (0ffffd2), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), AMD EPYC 9V45 96-Core Processor; durability default.

**100,000 articles, 2,000 categories, 2 links per article** (100 warm-up + 5000 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.78 / 1.01 ms | 0.68 / 0.83 ms | 0.34 / 0.42 ms | 0.33 / 0.41 ms | 0.34 / 0.42 ms |
| Article by primary key | 0.75 / 1.03 ms | 0.64 / 0.78 ms | 0.31 / 0.39 ms | 0.31 / 0.38 ms | 0.31 / 0.39 ms |
| Category page, first 10 | 15.18 / 19.22 ms | 1.26 / 1.79 ms | 0.83 / 1.20 ms | 0.83 / 1.17 ms | 0.84 / 1.23 ms |
| Date filter, page 3 | 5.07 / 6.51 ms | 1.08 / 1.37 ms | 0.64 / 0.80 ms | 0.64 / 0.82 ms | 0.65 / 0.86 ms |
| Article list, first 10 | 0.69 / 0.90 ms | 0.98 / 1.21 ms | 0.54 / 0.67 ms | 0.54 / 0.66 ms | 0.55 / 0.68 ms |
| Category detail, all its articles | 21.86 / 27.10 ms | 2.92 / 4.02 ms | 2.08 / 2.82 ms | 2.08 / 2.89 ms | 2.10 / 2.92 ms |
| Create article | 2.16 / 3.03 ms | 0.76 / 1.00 ms | 15.59 / 21.36 ms | 6.95 / 9.80 ms (23.53 ms) | 2.25 / 2.82 ms |
| Import a batch | 3.09 / 7.64 ms | 1.45 / 2.08 ms | 140.80 / 231.03 ms | 70.02 / 116.85 ms (130.52 ms) | 10.64 / 14.48 ms |
| Rename article | 1.54 / 2.41 ms | 0.47 / 0.63 ms | 13.13 / 18.59 ms | 3.01 / 3.84 ms (21.55 ms) | 1.45 / 1.82 ms |
| Move to another category | 1.43 / 2.07 ms | 0.60 / 0.78 ms | 24.04 / 34.85 ms | 8.87 / 12.13 ms (31.62 ms) | 2.38 / 2.96 ms |
| Bulk reschedule | 2.18 / 5.22 ms | 0.77 / 1.09 ms | 62.22 / 86.34 ms | 10.89 / 14.29 ms (74.11 ms) | 1.66 / 2.20 ms |
| Rename category | 1.30 / 3.07 ms | 0.46 / 0.78 ms | 23.98 / 43.17 ms | 7.82 / 13.01 ms (31.72 ms) | 3.67 / 5.26 ms |
| Delete article | 1.39 / 3.24 ms | 0.71 / 1.04 ms | 12.10 / 16.40 ms | 2.43 / 3.30 ms (19.29 ms) | 1.96 / 2.55 ms |
| Bulk delete | 2.25 / 5.52 ms | 1.06 / 1.49 ms | 52.86 / 75.18 ms | 10.76 / 14.55 ms (63.55 ms) | 5.27 / 6.68 ms |

### v4.6.0, fan-out study at 1,000 articles

Source: [docs/benchmarks/v4.6.0-full.json](docs/benchmarks/v4.6.0-full.json), written by `php artisan blog:benchmark --profile=full --seed=42 --repeat=1 --durability=default` on 2026-12-16T23:43:37+00:00. Package v4.6.0 (0ffffd2), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), Intel(R) Xeon(R) 6975P-C; durability default.

**1,000 articles, 25 categories, 1 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.66 / 0.75 ms | 0.80 / 0.90 ms | 0.38 / 0.47 ms | 0.38 / 0.48 ms | 0.41 / 0.49 ms |
| Article by primary key | 0.62 / 0.80 ms | 0.70 / 0.90 ms | 0.33 / 0.47 ms | 0.37 / 0.47 ms | 0.30 / 0.45 ms |
| Category page, first 10 | 1.21 / 1.43 ms | 1.07 / 1.38 ms | 0.72 / 0.99 ms | 0.79 / 0.99 ms | 0.86 / 1.02 ms |
| Date filter, page 3 | 0.95 / 1.11 ms | 1.08 / 1.47 ms | 0.71 / 0.86 ms | 0.70 / 0.82 ms | 0.81 / 0.85 ms |
| Article list, first 10 | 0.95 / 1.28 ms | 1.30 / 1.66 ms | 0.77 / 0.88 ms | 0.76 / 0.90 ms | 0.82 / 1.01 ms |
| Category detail, all its articles | 0.89 / 1.10 ms | 1.73 / 2.65 ms | 1.27 / 1.71 ms | 1.28 / 1.52 ms | 1.35 / 1.72 ms |
| Create article | 1.93 / 2.31 ms | 0.73 / 0.87 ms | 7.66 / 8.50 ms | 4.22 / 4.88 ms (15.08 ms) | 1.69 / 1.97 ms |
| Import a batch | 2.87 / 3.63 ms | 1.27 / 1.46 ms | 75.08 / 81.46 ms | 48.45 / 51.47 ms (79.35 ms) | 4.79 / 5.58 ms |
| Rename article | 1.12 / 1.49 ms | 0.44 / 0.50 ms | 6.31 / 7.28 ms | 2.84 / 3.27 ms (13.19 ms) | 0.96 / 1.10 ms |
| Move to another category | 0.78 / 1.02 ms | 0.53 / 0.59 ms | 10.96 / 12.03 ms | 5.04 / 5.57 ms (20.93 ms) | 1.89 / 2.23 ms |
| Bulk reschedule | 0.95 / 1.22 ms | 0.57 / 0.68 ms | 12.74 / 14.69 ms | 4.72 / 5.56 ms (21.46 ms) | 1.06 / 1.24 ms |
| Rename category | 0.96 / 1.29 ms | 0.41 / 0.70 ms | 9.92 / 13.23 ms | 4.10 / 4.73 ms (17.19 ms) | 2.03 / 2.75 ms |
| Delete article | 0.87 / 1.23 ms | 0.71 / 0.92 ms | 5.56 / 7.02 ms | 2.23 / 3.29 ms (13.90 ms) | 1.27 / 1.65 ms |
| Bulk delete | 1.20 / 3.06 ms | 0.89 / 1.00 ms | 11.25 / 12.92 ms | 4.48 / 5.23 ms (21.99 ms) | 1.92 / 2.33 ms |

**1,000 articles, 100 categories, 1 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.58 / 0.74 ms | 0.68 / 0.93 ms | 0.37 / 0.48 ms | 0.39 / 0.44 ms | 0.39 / 0.47 ms |
| Article by primary key | 0.64 / 0.77 ms | 0.72 / 0.90 ms | 0.37 / 0.44 ms | 0.36 / 0.46 ms | 0.42 / 0.46 ms |
| Category page, first 10 | 1.12 / 1.44 ms | 1.10 / 1.46 ms | 0.71 / 1.01 ms | 0.83 / 0.99 ms | 0.83 / 1.02 ms |
| Date filter, page 3 | 0.82 / 1.00 ms | 1.10 / 1.34 ms | 0.71 / 0.90 ms | 0.71 / 0.83 ms | 0.75 / 0.85 ms |
| Article list, first 10 | 0.71 / 0.90 ms | 1.06 / 1.26 ms | 0.65 / 0.74 ms | 0.62 / 0.74 ms | 0.67 / 0.74 ms |
| Category detail, all its articles | 0.64 / 0.86 ms | 0.93 / 1.31 ms | 0.64 / 0.81 ms | 0.62 / 0.82 ms | 0.62 / 0.82 ms |
| Create article | 1.90 / 3.60 ms | 0.74 / 0.89 ms | 5.68 / 6.67 ms | 3.67 / 4.31 ms (13.35 ms) | 1.52 / 1.71 ms |
| Import a batch | 2.70 / 3.80 ms | 1.26 / 1.40 ms | 59.47 / 73.79 ms | 43.59 / 47.05 ms (64.86 ms) | 3.15 / 3.70 ms |
| Rename article | 0.88 / 1.63 ms | 0.42 / 0.48 ms | 5.16 / 5.74 ms | 2.86 / 3.15 ms (12.12 ms) | 0.88 / 0.98 ms |
| Move to another category | 0.81 / 1.17 ms | 0.54 / 0.65 ms | 9.15 / 10.95 ms | 4.78 / 5.61 ms (14.23 ms) | 1.58 / 1.90 ms |
| Bulk reschedule | 0.79 / 0.88 ms | 0.58 / 0.66 ms | 9.24 / 10.30 ms | 4.79 / 5.36 ms (15.14 ms) | 0.99 / 1.15 ms |
| Rename category | 1.01 / 2.43 ms | 0.42 / 0.49 ms | 5.92 / 7.53 ms | 2.86 / 3.33 ms (13.05 ms) | 1.18 / 1.55 ms |
| Delete article | 0.72 / 0.93 ms | 0.73 / 0.80 ms | 4.55 / 5.59 ms | 2.33 / 2.77 ms (11.59 ms) | 1.16 / 1.41 ms |
| Bulk delete | 1.01 / 1.67 ms | 0.77 / 1.00 ms | 8.48 / 10.40 ms | 4.60 / 5.25 ms (14.25 ms) | 1.58 / 1.91 ms |

**1,000 articles, 25 categories, 4 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.63 / 0.81 ms | 0.74 / 1.01 ms | 0.39 / 0.50 ms | 0.41 / 0.50 ms | 0.42 / 0.50 ms |
| Article by primary key | 0.63 / 0.82 ms | 0.86 / 0.98 ms | 0.39 / 0.46 ms | 0.41 / 0.51 ms | 0.43 / 0.49 ms |
| Category page, first 10 | 1.40 / 1.75 ms | 1.21 / 1.50 ms | 0.83 / 1.02 ms | 0.90 / 1.05 ms | 0.91 / 1.05 ms |
| Date filter, page 3 | 0.89 / 1.04 ms | 1.36 / 1.43 ms | 0.73 / 0.87 ms | 0.79 / 0.88 ms | 0.82 / 0.90 ms |
| Article list, first 10 | 0.88 / 0.99 ms | 1.11 / 1.35 ms | 0.66 / 0.78 ms | 0.63 / 0.75 ms | 0.74 / 0.80 ms |
| Category detail, all its articles | 1.26 / 1.75 ms | 4.82 / 6.70 ms | 3.83 / 6.07 ms | 3.77 / 5.47 ms | 3.96 / 5.45 ms |
| Create article | 2.18 / 2.73 ms | 0.88 / 1.02 ms | 38.02 / 40.86 ms | 13.50 / 17.76 ms (46.80 ms) | 5.04 / 5.58 ms |
| Import a batch | 3.08 / 3.57 ms | 1.50 / 1.78 ms | 413.52 / 481.85 ms | 161.88 / 178.71 ms (359.05 ms) | 25.83 / 32.83 ms |
| Rename article | 1.21 / 1.42 ms | 0.50 / 0.58 ms | 28.96 / 34.08 ms | 3.35 / 3.96 ms (38.97 ms) | 3.75 / 3.98 ms |
| Move to another category | 1.00 / 1.19 ms | 0.56 / 0.71 ms | 46.10 / 48.66 ms | 14.21 / 18.89 ms (55.94 ms) | 3.51 / 3.84 ms |
| Bulk reschedule | 0.96 / 1.22 ms | 0.65 / 0.74 ms | 72.20 / 81.08 ms | 5.23 / 6.00 ms (85.00 ms) | 3.11 / 4.51 ms |
| Rename category | 0.95 / 1.13 ms | 0.43 / 0.50 ms | 35.42 / 43.56 ms | 9.54 / 12.12 ms (45.49 ms) | 5.63 / 6.38 ms |
| Delete article | 1.04 / 1.46 ms | 0.76 / 0.84 ms | 28.78 / 31.11 ms | 2.55 / 2.98 ms (37.96 ms) | 4.71 / 5.01 ms |
| Bulk delete | 1.24 / 2.52 ms | 1.00 / 1.19 ms | 58.45 / 62.15 ms | 5.03 / 6.04 ms (69.32 ms) | 8.10 / 9.16 ms |

**1,000 articles, 100 categories, 4 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.77 / 0.88 ms | 0.95 / 1.10 ms | 0.48 / 0.57 ms | 0.47 / 0.56 ms | 0.48 / 0.53 ms |
| Article by primary key | 0.71 / 0.88 ms | 0.68 / 0.98 ms | 0.32 / 0.46 ms | 0.34 / 0.45 ms | 0.36 / 0.48 ms |
| Category page, first 10 | 1.38 / 1.70 ms | 1.38 / 1.90 ms | 0.84 / 1.05 ms | 0.91 / 1.10 ms | 0.94 / 1.23 ms |
| Date filter, page 3 | 1.07 / 1.59 ms | 1.59 / 2.27 ms | 0.90 / 1.08 ms | 0.88 / 1.20 ms | 0.89 / 1.09 ms |
| Article list, first 10 | 0.87 / 1.10 ms | 1.32 / 1.61 ms | 0.69 / 0.95 ms | 0.74 / 0.82 ms | 0.71 / 1.00 ms |
| Category detail, all its articles | 0.81 / 0.98 ms | 1.75 / 1.99 ms | 1.29 / 1.51 ms | 1.32 / 1.59 ms | 1.32 / 1.50 ms |
| Create article | 1.73 / 1.96 ms | 0.77 / 0.88 ms | 13.35 / 14.59 ms | 5.91 / 6.65 ms (21.70 ms) | 2.33 / 2.67 ms |
| Import a batch | 2.76 / 3.38 ms | 1.37 / 1.52 ms | 147.71 / 163.71 ms | 74.11 / 87.34 ms (135.38 ms) | 13.02 / 15.12 ms |
| Rename article | 0.84 / 1.05 ms | 0.42 / 0.48 ms | 10.70 / 11.44 ms | 2.89 / 3.26 ms (15.24 ms) | 1.52 / 1.75 ms |
| Move to another category | 0.67 / 0.92 ms | 0.56 / 0.61 ms | 17.84 / 19.33 ms | 6.93 / 7.77 ms (26.79 ms) | 1.97 / 2.27 ms |
| Bulk reschedule | 0.85 / 0.98 ms | 0.62 / 0.68 ms | 24.89 / 27.04 ms | 4.54 / 5.32 ms (32.44 ms) | 1.39 / 1.53 ms |
| Rename category | 0.73 / 0.92 ms | 0.42 / 0.50 ms | 10.99 / 14.38 ms | 4.07 / 5.54 ms (17.95 ms) | 2.15 / 2.75 ms |
| Delete article | 0.78 / 0.96 ms | 0.71 / 0.82 ms | 9.88 / 11.16 ms | 2.22 / 2.75 ms (15.87 ms) | 2.02 / 2.32 ms |
| Bulk delete | 0.87 / 1.02 ms | 0.92 / 1.02 ms | 20.21 / 23.03 ms | 4.58 / 6.24 ms (31.34 ms) | 3.30 / 3.80 ms |

### earlier run: v4.1.0, 1,000 articles

Source: [docs/benchmarks/v4.1.0-smoke.json](docs/benchmarks/v4.1.0-smoke.json), written by `php artisan blog:benchmark --profile=smoke --seed=42 --repeat=5 --durability=default --link-order=unordered` on 2026-12-15T06:23:33+00:00. Package v4.1.0 (917b8a1), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), Intel(R) Xeon(R) 6975P-C; durability default.

**1,000 articles, 20 categories, 2 links per article** (10 warm-up + 100 measured samples x 5 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.62 / 0.78 ms | 0.77 / 0.92 ms | 0.37 / 0.46 ms | 0.38 / 0.47 ms | 0.40 / 0.48 ms |
| Article by primary key | 0.64 / 0.80 ms | 0.78 / 0.92 ms | 0.35 / 0.45 ms | 0.36 / 0.46 ms | 0.39 / 0.47 ms |
| Category page, first 10 | 1.33 / 1.66 ms | 1.13 / 1.43 ms | 0.76 / 1.01 ms | 0.75 / 1.02 ms | 0.86 / 1.03 ms |
| Date filter, page 3 | 0.82 / 1.05 ms | 1.20 / 1.39 ms | 0.69 / 0.87 ms | 0.70 / 0.85 ms | 0.74 / 0.88 ms |
| Article list, first 10 | 0.77 / 0.96 ms | 1.11 / 1.31 ms | 0.63 / 0.76 ms | 0.64 / 0.76 ms | 0.67 / 0.78 ms |
| Category detail, all its articles | 0.93 / 1.34 ms | 2.43 / 4.07 ms | 1.90 / 2.97 ms | 1.91 / 2.97 ms | 1.94 / 3.00 ms |
| Create article | 1.83 / 2.27 ms | 0.74 / 0.89 ms | 11.55 / 15.95 ms | 6.44 / 8.29 ms (19.92 ms) | 2.71 / 3.43 ms |
| Import a batch | 2.92 / 3.75 ms | 1.35 / 1.62 ms | 119.30 / 160.17 ms | 75.25 / 92.74 ms (111.85 ms) | 11.47 / 16.28 ms |
| Rename article | 0.97 / 1.28 ms | 0.43 / 0.51 ms | 8.76 / 13.05 ms | 2.96 / 3.55 ms (15.14 ms) | 1.77 / 2.41 ms |
| Move to another category | 0.85 / 1.15 ms | 0.54 / 0.62 ms | 14.39 / 20.68 ms | 6.90 / 9.16 ms (22.62 ms) | 2.54 / 3.56 ms |
| Bulk reschedule | 1.24 / 1.58 ms | 0.74 / 0.87 ms | 49.96 / 62.76 ms | 13.19 / 15.56 ms (64.23 ms) | 2.88 / 4.48 ms |
| Rename category | 0.90 / 1.21 ms | 0.41 / 0.49 ms | 19.13 / 31.48 ms | 7.63 / 11.40 ms (29.86 ms) | 4.14 / 6.84 ms |
| Delete article | 0.84 / 1.09 ms | 0.70 / 0.84 ms | 6.57 / 9.31 ms | 2.24 / 2.67 ms (14.33 ms) | 2.28 / 3.06 ms |
| Bulk delete | 1.20 / 1.61 ms | 0.99 / 1.15 ms | 28.24 / 46.56 ms | 11.26 / 13.78 ms (41.20 ms) | 5.04 / 9.80 ms |

Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: AutoSync sync 4993, AutoSync queue 4993.

### earlier run: v4.1.0, 1,000 articles, MongoDB writes wait for the journal

Source: [docs/benchmarks/v4.1.0-smoke-journaled.json](docs/benchmarks/v4.1.0-smoke-journaled.json), written by `php artisan blog:benchmark --profile=smoke --seed=42 --repeat=5 --durability=journaled --link-order=unordered` on 2026-12-15T06:22:04+00:00. Package v4.1.0 (917b8a1), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), AMD EPYC 9V45 96-Core Processor; durability journaled.

**1,000 articles, 20 categories, 2 links per article** (10 warm-up + 100 measured samples x 5 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.55 / 0.67 ms | 0.60 / 0.71 ms | 0.30 / 0.34 ms | 0.30 / 0.36 ms | 0.31 / 0.37 ms |
| Article by primary key | 0.55 / 0.67 ms | 0.60 / 0.69 ms | 0.28 / 0.33 ms | 0.28 / 0.34 ms | 0.29 / 0.35 ms |
| Category page, first 10 | 1.10 / 1.32 ms | 0.98 / 1.12 ms | 0.67 / 0.75 ms | 0.67 / 0.77 ms | 0.68 / 0.78 ms |
| Date filter, page 3 | 0.71 / 0.83 ms | 0.90 / 1.05 ms | 0.57 / 0.64 ms | 0.57 / 0.65 ms | 0.58 / 0.66 ms |
| Article list, first 10 | 0.65 / 0.82 ms | 0.89 / 1.04 ms | 0.51 / 0.61 ms | 0.51 / 0.61 ms | 0.53 / 0.64 ms |
| Category detail, all its articles | 0.72 / 0.93 ms | 1.88 / 3.09 ms | 1.51 / 2.41 ms | 1.52 / 2.40 ms | 1.52 / 2.37 ms |
| Create article | 1.91 / 2.30 ms | 0.97 / 1.20 ms | 9.99 / 14.05 ms | 5.99 / 7.91 ms (19.02 ms) | 2.84 / 3.44 ms |
| Import a batch | 2.79 / 3.41 ms | 1.58 / 1.84 ms | 98.32 / 139.70 ms | 66.80 / 86.51 ms (98.37 ms) | 8.65 / 11.57 ms |
| Rename article | 1.04 / 1.38 ms | 0.51 / 0.71 ms | 7.31 / 10.78 ms | 2.84 / 3.43 ms (14.79 ms) | 1.87 / 2.37 ms |
| Move to another category | 0.90 / 1.22 ms | 0.57 / 0.72 ms | 12.14 / 16.96 ms | 6.01 / 8.00 ms (21.08 ms) | 2.88 / 3.53 ms |
| Bulk reschedule | 1.24 / 1.52 ms | 0.78 / 1.03 ms | 38.81 / 50.56 ms | 11.87 / 14.79 ms (54.76 ms) | 2.14 / 3.32 ms |
| Rename category | 1.00 / 1.28 ms | 0.48 / 0.69 ms | 16.02 / 27.14 ms | 6.60 / 10.31 ms (25.63 ms) | 3.80 / 6.01 ms |
| Delete article | 0.85 / 1.12 ms | 0.73 / 0.92 ms | 5.58 / 8.25 ms | 2.17 / 2.63 ms (14.04 ms) | 2.21 / 2.86 ms |
| Bulk delete | 1.17 / 1.48 ms | 0.97 / 1.19 ms | 23.66 / 38.23 ms | 10.86 / 13.19 ms (37.19 ms) | 4.22 / 7.29 ms |

Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: AutoSync sync 4993, AutoSync queue 4993.

### earlier run: v4.1.0, 10,000 articles

Source: [docs/benchmarks/v4.1.0-medium.json](docs/benchmarks/v4.1.0-medium.json), written by `php artisan blog:benchmark --profile=medium --seed=42 --repeat=5 --durability=default --link-order=unordered` on 2026-12-15T07:50:30+00:00. Package v4.1.0 (917b8a1), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), AMD EPYC 9V74 80-Core Processor; durability default.

**10,000 articles, 200 categories, 2 links per article** (50 warm-up + 1000 measured samples x 5 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.81 / 1.09 ms | 0.84 / 1.01 ms | 0.42 / 0.50 ms | 0.42 / 0.50 ms | 0.42 / 0.51 ms |
| Article by primary key | 0.79 / 1.05 ms | 0.81 / 0.97 ms | 0.40 / 0.47 ms | 0.40 / 0.47 ms | 0.40 / 0.49 ms |
| Category page, first 10 | 1.81 / 2.34 ms | 1.34 / 1.62 ms | 0.90 / 1.07 ms | 0.89 / 1.07 ms | 0.91 / 1.08 ms |
| Date filter, page 3 | 1.03 / 1.47 ms | 1.28 / 1.61 ms | 0.77 / 0.96 ms | 0.76 / 0.94 ms | 0.77 / 0.97 ms |
| Article list, first 10 | 0.88 / 1.21 ms | 1.20 / 1.43 ms | 0.68 / 0.82 ms | 0.68 / 0.82 ms | 0.69 / 0.84 ms |
| Category detail, all its articles | 1.25 / 1.68 ms | 3.06 / 4.49 ms | 2.37 / 3.53 ms | 2.36 / 3.51 ms | 2.37 / 3.53 ms |
| Create article | 2.43 / 14.20 ms | 0.87 / 1.08 ms | 15.82 / 21.28 ms | 8.76 / 11.35 ms (24.00 ms) | 2.84 / 3.46 ms |
| Import a batch | 3.31 / 40.80 ms | 1.55 / 2.00 ms | 136.73 / 201.64 ms | 87.44 / 123.30 ms (120.43 ms) | 14.43 / 20.25 ms |
| Rename article | 1.36 / 18.82 ms | 0.49 / 0.63 ms | 11.48 / 15.94 ms | 3.48 / 4.15 ms (20.57 ms) | 1.78 / 2.36 ms |
| Move to another category | 1.22 / 19.11 ms | 0.58 / 0.74 ms | 18.91 / 25.90 ms | 9.20 / 11.83 ms (27.41 ms) | 2.71 / 3.35 ms |
| Bulk reschedule | 1.50 / 14.49 ms | 0.79 / 0.99 ms | 53.76 / 76.70 ms | 13.16 / 15.75 ms (68.36 ms) | 3.76 / 4.87 ms |
| Rename category | 1.22 / 9.29 ms | 0.44 / 0.56 ms | 24.86 / 42.25 ms | 9.85 / 16.08 ms (34.71 ms) | 4.45 / 7.23 ms |
| Delete article | 1.23 / 7.46 ms | 0.79 / 0.95 ms | 9.22 / 12.03 ms | 2.67 / 3.24 ms (15.33 ms) | 2.39 / 2.96 ms |
| Bulk delete | 1.46 / 16.13 ms | 1.05 / 1.29 ms | 33.23 / 63.94 ms | 12.06 / 14.39 ms (45.21 ms) | 5.78 / 11.15 ms |

Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: AutoSync sync 40824, AutoSync queue 40824.

### earlier run: v4.1.0, 100,000 articles

Source: [docs/benchmarks/v4.1.0-large.json](docs/benchmarks/v4.1.0-large.json), written by `php artisan blog:benchmark --profile=large --seed=42 --repeat=1 --durability=default --link-order=unordered` on 2026-12-15T07:46:00+00:00. Package v4.1.0 (917b8a1), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), Intel(R) Xeon(R) 6975P-C; durability default.

**100,000 articles, 2,000 categories, 2 links per article** (100 warm-up + 5000 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.77 / 0.97 ms | 0.83 / 1.00 ms | 0.39 / 0.50 ms | 0.40 / 0.50 ms | 0.43 / 0.52 ms |
| Article by primary key | 0.78 / 1.04 ms | 0.83 / 1.00 ms | 0.38 / 0.50 ms | 0.39 / 0.50 ms | 0.41 / 0.50 ms |
| Category page, first 10 | 10.86 / 13.21 ms | 1.30 / 1.67 ms | 0.91 / 1.15 ms | 0.90 / 1.15 ms | 0.96 / 1.17 ms |
| Date filter, page 3 | 3.88 / 4.88 ms | 1.43 / 1.64 ms | 0.83 / 1.07 ms | 0.82 / 1.00 ms | 0.85 / 1.00 ms |
| Article list, first 10 | 0.83 / 1.01 ms | 1.28 / 1.49 ms | 0.68 / 0.83 ms | 0.69 / 0.83 ms | 0.73 / 0.85 ms |
| Category detail, all its articles | 15.27 / 18.62 ms | 3.74 / 4.64 ms | 2.56 / 3.21 ms | 2.57 / 3.19 ms | 2.62 / 3.25 ms |
| Create article | 1.76 / 2.22 ms | 0.81 / 0.99 ms | 11.97 / 15.48 ms | 6.69 / 8.83 ms (19.78 ms) | 2.65 / 3.22 ms |
| Import a batch | 2.87 / 3.85 ms | 1.63 / 2.07 ms | 125.76 / 155.96 ms | 79.46 / 102.32 ms (110.81 ms) | 16.00 / 19.23 ms |
| Rename article | 0.97 / 1.23 ms | 0.46 / 0.55 ms | 9.15 / 12.03 ms | 3.13 / 3.85 ms (13.86 ms) | 1.73 / 2.07 ms |
| Move to another category | 0.94 / 1.27 ms | 0.58 / 0.68 ms | 16.68 / 21.59 ms | 7.83 / 10.08 ms (25.21 ms) | 2.75 / 3.30 ms |
| Bulk reschedule | 1.75 / 2.35 ms | 0.90 / 1.18 ms | 52.48 / 67.52 ms | 14.20 / 18.72 ms (66.07 ms) | 2.45 / 3.07 ms |
| Rename category | 0.99 / 1.72 ms | 0.45 / 0.71 ms | 19.85 / 35.14 ms | 7.65 / 12.41 ms (29.11 ms) | 4.31 / 6.82 ms |
| Delete article | 0.89 / 1.22 ms | 0.75 / 0.95 ms | 7.15 / 9.57 ms | 2.36 / 3.06 ms (13.81 ms) | 2.31 / 2.86 ms |
| Bulk delete | 1.76 / 2.47 ms | 1.18 / 1.49 ms | 33.37 / 44.47 ms | 12.33 / 17.43 ms (44.62 ms) | 7.07 / 8.73 ms |

Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: AutoSync sync 36097, AutoSync queue 36097.

### earlier run: v4.1.0, fan-out study at 1,000 articles (the scales of the 2026-11-29 run)

Source: [docs/benchmarks/v4.1.0-full.json](docs/benchmarks/v4.1.0-full.json), written by `php artisan blog:benchmark --profile=full --seed=42 --repeat=1 --durability=default --link-order=unordered` on 2026-12-15T06:18:13+00:00. Package v4.1.0 (917b8a1), MySQL 8.4.13, MongoDB 8.0.40, PHP 8.5.13, laravel/framework v13.46.0; GitHub Actions ubuntu-latest hosted runner (shared virtual machine; one profile per runner), AMD EPYC 9V74 80-Core Processor; durability default.

**1,000 articles, 25 categories, 1 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.76 / 0.85 ms | 0.77 / 0.85 ms | 0.39 / 0.44 ms | 0.39 / 0.43 ms | 0.40 / 0.44 ms |
| Article by primary key | 0.74 / 0.86 ms | 0.77 / 0.83 ms | 0.38 / 0.41 ms | 0.37 / 0.42 ms | 0.39 / 0.44 ms |
| Category page, first 10 | 1.36 / 1.59 ms | 1.18 / 1.29 ms | 0.82 / 0.88 ms | 0.82 / 0.93 ms | 0.83 / 0.92 ms |
| Date filter, page 3 | 0.97 / 1.12 ms | 1.19 / 1.25 ms | 0.75 / 0.84 ms | 0.73 / 0.86 ms | 0.75 / 0.81 ms |
| Article list, first 10 | 0.86 / 1.06 ms | 1.09 / 1.18 ms | 0.66 / 0.71 ms | 0.65 / 0.74 ms | 0.66 / 0.73 ms |
| Category detail, all its articles | 0.93 / 1.10 ms | 1.93 / 2.13 ms | 1.46 / 1.63 ms | 1.43 / 1.61 ms | 1.51 / 1.81 ms |
| Create article | 2.32 / 3.05 ms | 0.76 / 0.96 ms | 6.53 / 7.74 ms | 4.74 / 5.73 ms (14.91 ms) | 1.78 / 2.00 ms |
| Import a batch | 3.31 / 11.84 ms | 1.30 / 1.69 ms | 61.86 / 76.41 ms | 49.39 / 56.94 ms (64.26 ms) | 4.77 / 5.60 ms |
| Rename article | 1.24 / 10.51 ms | 0.42 / 0.45 ms | 4.96 / 5.55 ms | 3.11 / 3.43 ms (12.16 ms) | 0.94 / 1.09 ms |
| Move to another category | 1.08 / 29.22 ms | 0.50 / 0.60 ms | 8.80 / 9.63 ms | 5.58 / 5.89 ms (18.44 ms) | 1.93 / 2.16 ms |
| Bulk reschedule | 1.36 / 12.28 ms | 0.60 / 0.74 ms | 10.23 / 16.59 ms | 5.17 / 6.23 ms (20.63 ms) | 1.21 / 1.44 ms |
| Rename category | 1.27 / 2.56 ms | 0.40 / 0.60 ms | 9.13 / 13.95 ms | 4.78 / 6.50 ms (16.58 ms) | 2.17 / 2.94 ms |
| Delete article | 1.14 / 5.45 ms | 0.72 / 1.06 ms | 3.89 / 4.52 ms | 2.43 / 2.75 ms (13.52 ms) | 1.31 / 1.47 ms |
| Bulk delete | 1.20 / 2.65 ms | 0.85 / 0.91 ms | 7.52 / 7.92 ms | 4.71 / 5.10 ms (16.95 ms) | 1.97 / 2.22 ms |

**1,000 articles, 100 categories, 1 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.74 / 0.86 ms | 0.78 / 0.84 ms | 0.40 / 0.46 ms | 0.39 / 0.44 ms | 0.41 / 0.45 ms |
| Article by primary key | 0.75 / 0.83 ms | 0.76 / 0.85 ms | 0.37 / 0.41 ms | 0.38 / 0.42 ms | 0.38 / 0.44 ms |
| Category page, first 10 | 1.26 / 1.43 ms | 1.15 / 1.23 ms | 0.83 / 0.92 ms | 0.79 / 0.87 ms | 0.82 / 0.92 ms |
| Date filter, page 3 | 1.02 / 1.26 ms | 1.25 / 1.33 ms | 0.76 / 0.83 ms | 0.74 / 0.80 ms | 0.75 / 0.85 ms |
| Article list, first 10 | 0.89 / 1.06 ms | 1.12 / 1.22 ms | 0.67 / 0.74 ms | 0.66 / 0.72 ms | 0.68 / 0.73 ms |
| Category detail, all its articles | 0.88 / 1.06 ms | 1.12 / 1.29 ms | 0.70 / 0.83 ms | 0.70 / 0.86 ms | 0.70 / 0.82 ms |
| Create article | 2.27 / 3.06 ms | 0.76 / 0.87 ms | 5.27 / 5.88 ms | 4.21 / 4.70 ms (13.54 ms) | 1.61 / 1.75 ms |
| Import a batch | 3.29 / 49.05 ms | 1.35 / 1.58 ms | 49.50 / 56.66 ms | 43.30 / 53.29 ms (53.90 ms) | 3.52 / 4.05 ms |
| Rename article | 1.38 / 15.63 ms | 0.41 / 0.48 ms | 4.16 / 4.56 ms | 3.08 / 3.54 ms (12.32 ms) | 0.84 / 0.94 ms |
| Move to another category | 1.12 / 29.63 ms | 0.51 / 0.61 ms | 7.45 / 8.27 ms | 5.12 / 5.76 ms (14.44 ms) | 1.67 / 1.84 ms |
| Bulk reschedule | 1.32 / 28.67 ms | 0.58 / 0.68 ms | 7.68 / 9.72 ms | 5.30 / 5.99 ms (18.19 ms) | 1.00 / 1.18 ms |
| Rename category | 1.22 / 17.00 ms | 0.41 / 0.52 ms | 4.98 / 6.57 ms | 3.19 / 3.93 ms (14.03 ms) | 1.18 / 1.39 ms |
| Delete article | 1.16 / 16.74 ms | 0.71 / 0.86 ms | 3.33 / 4.40 ms | 2.44 / 2.98 ms (13.01 ms) | 1.18 / 1.39 ms |
| Bulk delete | 1.21 / 7.30 ms | 0.83 / 0.95 ms | 6.59 / 7.12 ms | 4.68 / 5.27 ms (15.67 ms) | 1.71 / 1.84 ms |

**1,000 articles, 25 categories, 4 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.96 / 1.86 ms | 0.91 / 1.08 ms | 0.45 / 0.54 ms | 0.44 / 0.54 ms | 0.45 / 0.58 ms |
| Article by primary key | 1.03 / 2.16 ms | 0.98 / 1.22 ms | 0.48 / 0.56 ms | 0.47 / 0.63 ms | 0.47 / 0.98 ms |
| Category page, first 10 | 1.82 / 2.00 ms | 1.38 / 1.53 ms | 0.93 / 1.00 ms | 0.92 / 1.04 ms | 0.93 / 1.04 ms |
| Date filter, page 3 | 1.03 / 1.23 ms | 1.26 / 1.36 ms | 0.80 / 0.85 ms | 0.79 / 0.89 ms | 0.79 / 0.88 ms |
| Article list, first 10 | 0.89 / 1.10 ms | 1.17 / 1.28 ms | 0.71 / 0.77 ms | 0.69 / 0.73 ms | 0.70 / 0.74 ms |
| Category detail, all its articles | 1.58 / 2.31 ms | 5.75 / 8.06 ms | 4.62 / 6.90 ms | 4.59 / 7.11 ms | 4.63 / 6.85 ms |
| Create article | 2.69 / 145.51 ms | 0.91 / 1.14 ms | 34.22 / 38.62 ms | 16.16 / 18.24 ms (46.90 ms) | 4.81 / 5.37 ms |
| Import a batch | 3.88 / 19.02 ms | 1.56 / 1.76 ms | 375.18 / 425.20 ms | 205.92 / 254.15 ms (303.77 ms) | 23.08 / 28.07 ms |
| Rename article | 1.42 / 8.26 ms | 0.50 / 0.60 ms | 22.60 / 29.43 ms | 3.45 / 4.38 ms (32.51 ms) | 3.28 / 3.81 ms |
| Move to another category | 1.21 / 11.67 ms | 0.59 / 0.72 ms | 40.44 / 53.36 ms | 16.66 / 19.67 ms (51.46 ms) | 3.36 / 3.71 ms |
| Bulk reschedule | 1.39 / 9.33 ms | 0.68 / 0.82 ms | 56.14 / 63.85 ms | 5.58 / 6.15 ms (69.71 ms) | 4.53 / 6.10 ms |
| Rename category | 1.27 / 1.64 ms | 0.49 / 0.55 ms | 35.16 / 52.83 ms | 12.05 / 13.91 ms (46.74 ms) | 5.86 / 6.55 ms |
| Delete article | 1.27 / 8.75 ms | 0.78 / 0.84 ms | 19.38 / 21.45 ms | 2.60 / 2.76 ms (28.27 ms) | 4.50 / 4.97 ms |
| Bulk delete | 1.37 / 14.53 ms | 0.97 / 1.29 ms | 40.72 / 45.66 ms | 5.24 / 6.11 ms (50.58 ms) | 8.12 / 8.98 ms |

Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: AutoSync sync 631, AutoSync queue 631.

**1,000 articles, 100 categories, 4 links per article** (5 warm-up + 40 measured samples x 1 repetitions). p50 / p95 per call; AutoSync queue: the call, then (in brackets) the p50 until every copy is written.

| Operation | MySQL | MongoDB refs | AutoSync sync | AutoSync queue | Manual copies |
|---|---:|---:|---:|---:|---:|
| Article detail (by slug) | 0.78 / 0.91 ms | 0.81 / 0.87 ms | 0.41 / 0.47 ms | 0.40 / 0.44 ms | 0.42 / 0.47 ms |
| Article by primary key | 0.87 / 1.16 ms | 0.91 / 1.02 ms | 0.44 / 0.51 ms | 0.43 / 0.54 ms | 0.45 / 0.55 ms |
| Category page, first 10 | 1.56 / 1.91 ms | 1.47 / 1.62 ms | 0.91 / 1.02 ms | 0.90 / 0.98 ms | 0.90 / 1.03 ms |
| Date filter, page 3 | 1.16 / 1.34 ms | 1.45 / 1.83 ms | 0.82 / 0.89 ms | 0.80 / 0.88 ms | 0.84 / 1.02 ms |
| Article list, first 10 | 0.97 / 1.16 ms | 1.32 / 1.54 ms | 0.72 / 0.78 ms | 0.72 / 0.87 ms | 0.73 / 0.80 ms |
| Category detail, all its articles | 0.95 / 1.15 ms | 1.91 / 2.25 ms | 1.44 / 1.71 ms | 1.43 / 1.70 ms | 1.45 / 1.69 ms |
| Create article | 2.62 / 77.28 ms | 0.84 / 0.99 ms | 12.47 / 14.52 ms | 7.30 / 8.57 ms (22.76 ms) | 2.52 / 3.15 ms |
| Import a batch | 3.81 / 10.38 ms | 1.50 / 1.69 ms | 120.63 / 151.26 ms | 78.51 / 87.65 ms (107.25 ms) | 13.18 / 15.25 ms |
| Rename article | 1.46 / 33.83 ms | 0.44 / 0.52 ms | 9.12 / 10.47 ms | 3.39 / 3.78 ms (15.57 ms) | 1.52 / 1.76 ms |
| Move to another category | 1.18 / 7.36 ms | 0.54 / 0.67 ms | 15.89 / 21.48 ms | 8.47 / 10.16 ms (24.78 ms) | 2.06 / 2.97 ms |
| Bulk reschedule | 1.38 / 24.23 ms | 0.64 / 0.75 ms | 19.75 / 29.51 ms | 5.44 / 6.96 ms (29.85 ms) | 1.97 / 2.60 ms |
| Rename category | 1.21 / 16.22 ms | 0.42 / 0.49 ms | 11.29 / 21.95 ms | 5.02 / 6.47 ms (21.52 ms) | 2.21 / 2.63 ms |
| Delete article | 1.25 / 21.53 ms | 0.75 / 0.84 ms | 7.19 / 8.22 ms | 2.47 / 2.83 ms (13.95 ms) | 2.05 / 2.46 ms |
| Bulk delete | 1.35 / 23.12 ms | 0.87 / 1.11 ms | 13.74 / 16.41 ms | 4.82 / 5.45 ms (23.92 ms) | 3.27 / 3.62 ms |

Link order (checked unordered): reads or stored states that matched only once the order of the categories was ignored: AutoSync sync 481, AutoSync queue 481.

![Latency per operation, p50 and p95, v4.6.0, 1,000 articles](docs/benchmarks/v4.6.0-smoke.svg)

![Latency per operation, p50 and p95, v4.6.0, 1,000 articles, MongoDB writes wait for the journal](docs/benchmarks/v4.6.0-smoke-journaled.svg)

![Latency per operation, p50 and p95, v4.6.0, 10,000 articles](docs/benchmarks/v4.6.0-medium.svg)

![Latency per operation, p50 and p95, v4.6.0, 100,000 articles](docs/benchmarks/v4.6.0-large.svg)

![Latency per operation, p50 and p95, v4.6.0, fan-out study at 1,000 articles](docs/benchmarks/v4.6.0-full.svg)

![Latency per operation, p50 and p95, earlier run: v4.1.0, 1,000 articles](docs/benchmarks/v4.1.0-smoke.svg)

![Latency per operation, p50 and p95, earlier run: v4.1.0, 1,000 articles, MongoDB writes wait for the journal](docs/benchmarks/v4.1.0-smoke-journaled.svg)

![Latency per operation, p50 and p95, earlier run: v4.1.0, 10,000 articles](docs/benchmarks/v4.1.0-medium.svg)

![Latency per operation, p50 and p95, earlier run: v4.1.0, 100,000 articles](docs/benchmarks/v4.1.0-large.svg)

![Latency per operation, p50 and p95, earlier run: v4.1.0, fan-out study at 1,000 articles (the scales of the 2026-11-29 run)](docs/benchmarks/v4.1.0-full.svg)

Every run above passed its checks (identical results across the five implementations, consistent links in both directions, no full collection or table scan on the reads). Raw samples per repetition, p99, mean and standard deviation, memory, database commands per call, storage and query plans are in the JSON files and in the generated reports of the demo (https://github.com/offline-agency/laravel-mongodb-blog/tree/main/docs/benchmarks).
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

What the report means (since 4.4.0):

- The documents hold only what the model sets on `save()` (usually `_id` and timestamps) unless `--payload=<bytes>` (0 - 1048576) adds a `benchmark_payload` filler field of that size; the first line states which.
- Each row reports the number of operations it timed, the total and the average per operation. Insert, Update and Delete are one operation per document. **Read is batched**: one query per chunk of up to 250 documents, so its operation count is the number of queries and its average is per query (4.1 divided the read total by the number of documents, which understated the cost of a query).

It creates `count` **empty** documents with `save()`, reads, touches and deletes only those, and removes them at the end (also when an operation fails). It does not call `storeWithSync()` / `updateWithSync()` / `destroyWithSync()` and writes no relationship, so it does **not** measure target sync, and the reported read time is the total of the chunked reads divided by `count`. Use it to spot a slow server, connection or model listener, not to compare designs.

Safety: existing documents are never read or changed. Its documents are identified by the exact `_id` of its successful insert commands: reads use the model's query plus that `_id`, the update and delete of an `MDModel` are pinned to it, and the final cleanup deletes by that `_id` only. A document that a model listener or observer inserts into the same collection is never read, written or removed. Inside an active MongoDB transaction the final cleanup runs in the transaction's session. On a `SoftDeletes` model the measured delete is the model's own soft delete, and the final cleanup physically removes the inserted documents (trashed ones included). The model must be stored in MongoDB and keyed by its document `_id` (`id` / `_id`): a model keyed by another field is refused with exit code 1. On a connection with a table `prefix` the documents are recorded on the prefixed collection. If the run cannot record the `_id` of every document it saved, it exits with code 1, reports no benchmark and names the collection where the unidentified documents are left. It runs only in the `local` and `testing` environments unless `--force` is passed.

Guidance on the cost of sync for your own models (fan-out, document size, indexes): [docs/4.x/performance.md](docs/4.x/performance.md).
