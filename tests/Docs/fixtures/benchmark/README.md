# Fixture

<!-- benchmark-summary:start -->
| Operation | p50 | p95 |
| --- | --- | --- |
| store | 1.23 ms | 2.50 ms |
| update | 10.01 ms | |

Throughput: 812 ops/s. Source: [results](docs/benchmarks/results.json) (`docs/benchmarks/results.json`).
<!-- benchmark-summary:end -->

```bash
php artisan blog:benchmark --timeout=500ms
```
