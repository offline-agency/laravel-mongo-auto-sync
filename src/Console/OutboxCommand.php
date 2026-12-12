<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Outbox\OutboxWorker;

/**
 * Worker of durable background sync (docs/4.x/durable-sync.md): applies the outbox intents of the given
 * connections (and tenants), retries failures with backoff, turns exhausted intents into dead letters and prunes
 * the applied ones after outbox.retention_days. Safe to run in several processes at once.
 */
class OutboxCommand extends Command
{
    protected $signature = 'mongo-sync:outbox
        {--connection=* : Connection(s) whose database holds the outbox (default: the default connection)}
        {--tenant=* : Tenant(s) to process, inside the configured context_resolver}
        {--once : Process one batch and exit}
        {--limit=100 : Intents claimed per batch and per connection}
        {--lease= : Lease of a claimed intent in seconds (default: outbox.lease_seconds)}
        {--sleep=5 : Seconds to wait after a batch that found nothing}
        {--max-batches=0 : Exit after this many batches (0: no limit)}
        {--stop-when-empty : Exit after a batch that found nothing}
        {--setup : Create the outbox indexes and exit}
        {--requeue-dead : Move the dead letters back to pending and exit}';

    protected $description = 'Apply the durable background sync intents (outbox)';

    public function handle(): int
    {
        $limit = $this->integerOption('limit', 1);
        $lease = $this->integerOption('lease', 1, config('laravel-mongo-auto-sync.outbox.lease_seconds', 60));
        $sleep = $this->integerOption('sleep', 0);
        $maxBatches = $this->integerOption('max-batches', 0);
        if ($limit === null || $lease === null || $sleep === null || $maxBatches === null) {
            return self::FAILURE;
        }
        $tenants = $this->stringListOption('tenant');
        if ($tenants !== [] && SyncContext::resolver() === null) {
            $this->error('--tenant needs a context_resolver.');

            return self::FAILURE;
        }
        $connections = $this->stringListOption('connection');
        $scopes = [];
        foreach ($tenants === [] ? [null] : $tenants as $tenant) {
            foreach ($connections === [] ? [DB::getDefaultConnection()] : $connections as $connection) {
                $scopes[] = [$connection, $tenant];
            }
        }
        $owner = sprintf('%s:%d:%s', gethostname(), getmypid(), bin2hex(random_bytes(6)));

        if ($this->option('setup')) {
            $this->each($scopes, $owner, fn (OutboxWorker $worker, string $label) => $this->info("Outbox indexes on {$label}: ".implode(', ', $worker->setup()).'.'));

            return self::SUCCESS;
        }
        if ($this->option('requeue-dead')) {
            $this->each($scopes, $owner, fn (OutboxWorker $worker, string $label) => $this->info("Requeued {$worker->requeueDead()} dead letters on {$label}."));

            return self::SUCCESS;
        }

        for ($batch = 1; ; $batch++) {
            $found = 0;
            $this->each($scopes, $owner, function (OutboxWorker $worker, string $label) use ($limit, $lease, &$found) {
                $stats = $worker->process($limit, $lease);
                $pruned = $worker->prune();
                $found += array_sum($stats);
                if (array_sum($stats) + $pruned > 0) {
                    $this->line(sprintf('%s: %d done, %d retried, %d dead, %d stale, %d pruned.', $label, $stats['done'], $stats['retried'], $stats['dead'], $stats['stale'], $pruned));
                }
            });
            if ($this->option('once') || $batch === $maxBatches || ($found === 0 && $this->option('stop-when-empty'))) {
                return self::SUCCESS;
            }
            if ($found === 0) {
                Sleep::for($sleep)->seconds();
            }
        }
    }

    /**
     * Run $callback with a worker for every connection and tenant, inside the tenant.
     *
     * @param  list<array{string, string|null}>  $scopes
     * @param  callable(OutboxWorker, string): void  $callback
     */
    private function each(array $scopes, string $owner, callable $callback): void
    {
        foreach ($scopes as [$connection, $tenant]) {
            $worker = new OutboxWorker($connection, $tenant, $owner);
            $label = $tenant === null ? $connection : "{$connection} (tenant {$tenant})";
            $run = fn () => $callback($worker, $label);
            // a --tenant option was validated against a configured resolver
            $tenant === null ? $run() : SyncContext::resolver()?->run($tenant, $run);
        }
    }

    private function integerOption(string $name, int $min, mixed $default = null): ?int
    {
        $value = $this->option($name) ?? $default;
        if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            if ((int) $value >= $min) {
                return (int) $value;
            }
        }
        $this->error("--{$name} must be an integer of at least {$min}.");

        return null;
    }

    /**
     * @return list<string>
     */
    private function stringListOption(string $name): array
    {
        $values = $this->option($name);

        return array_values(array_filter(is_array($values) ? $values : [], fn ($value) => is_string($value) && $value !== ''));
    }
}
