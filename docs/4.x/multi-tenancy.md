# Multi-tenancy and connections

Target sync always runs in the database of the source, on the synchronous path and in queued jobs, whatever the worker's default connection. The full reference is [../tenancy.md](../tenancy.md); this page is the summary. Sources: `src/Context/SyncContext.php`, `src/Context/SyncContextResolver.php`.

## Rules

- A source on another connection (`$post->setConnection('tenant_b')`, `Post::on('tenant_b')`) syncs its targets on that connection.
- A target model declared on the same connection as the source model follows the source; a target model with its own `$connection` is always written there.
- Referenced (`HasOne` / `HasMany`) children follow the same rule.
- Target lookups apply the target model's global scopes, so a tenant scope keeps writes inside the tenant: a target outside the scope is never written.
- The queue connection (`queue_connection`) is independent of the data connection.

## Queued jobs

Each `SyncTargetJob` records a `SyncContext` with logical identifiers only: the connection name, the database it pointed to at dispatch, and a tenant id (or `null`). No host, DSN or credential is serialised. Before any read or write the worker checks that the connection still points to that database; otherwise the job throws `SyncContextException` and writes nothing.

## Tenant databases selected at runtime

When one connection name serves many tenant databases, implement `OfflineAgency\MongoAutoSync\Context\SyncContextResolver` and set its class name as `context_resolver` in `config/laravel-mongo-auto-sync.php`. The interface has two methods:

```php
interface SyncContextResolver
{
    // the logical tenant id of the source, captured at dispatch; null when the source is not tenant scoped
    public function current(MDModel $source): ?string;

    // run $callback with $tenant active and restore the previous tenant afterwards, also on exceptions;
    // an unknown tenant must throw (SyncContextException), never fall back to another database
    public function run(string $tenant, callable $callback): mixed;
}
```

A complete implementation is in [../tenancy.md](../tenancy.md#tenant-databases-selected-at-runtime) and `tests/Context/TestTenantResolver.php`.

## Limits

- A source and a target on two connections are written independently: no cross-connection transaction.
- Two jobs of the same source are not ordered ([consistency.md](consistency.md)).
- `mongo-sync:analyse` scans each model on its declared connection.
