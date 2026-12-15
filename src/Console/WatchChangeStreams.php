<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamWorker;
use OfflineAgency\MongoAutoSync\Exceptions\ChangeStreamResyncRequiredException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use Throwable;

/**
 * mongo-sync:watch: sync the targets of writes made outside the package (raw driver writes, other services, mongosh)
 * from a MongoDB change stream on an allowlist of source models. See docs/4.x/change-streams.md.
 *
 * Exit codes: 0 = stopped by --max-events / --timeout / --memory / SIGTERM / SIGINT, or --status;
 * 1 = configuration, topology, lease or sync error (the failed event is processed again on the next start);
 * 2 = resync required (invalidate, drop / rename, lost resume token, missing pre-image).
 */
class WatchChangeStreams extends Command
{
    public const RESYNC_REQUIRED = 2;

    protected $signature = 'mongo-sync:watch
        {--model=* : Source model class to watch (repeatable; default: laravel-mongo-auto-sync.change_streams.models)}
        {--name=default : Name of the stream: its checkpoint and its lease (one running process per name)}
        {--max-events= : Stop after this many change events}
        {--timeout= : Stop after this many seconds}
        {--memory= : Stop once the process uses this many megabytes (the supervisor starts a fresh one)}
        {--wait : Stand by while another process runs the stream, and take it over when its lease expires}
        {--reset : Forget the stored resume token and start from now}
        {--status : Show the stored state of the streams (checkpoint, lease, lag, failures) and exit}
        {--json : With --status, print JSON}';

    protected $description = 'Sync the targets of external writes from a MongoDB change stream';

    private bool $stopping = false;

    public function handle(): int
    {
        // the console application reuses the command instance
        $this->stopping = false;
        $maxEvents = $this->positiveInteger('max-events');
        $memory = $this->positiveInteger('memory');
        $timeout = $this->option('timeout');
        $timeout = $timeout === null ? null : filter_var($timeout, FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0]]);
        if ($maxEvents === false || $memory === false || $timeout === false) {
            $this->error('--max-events and --memory must be positive integers and --timeout a number of seconds.');

            return self::FAILURE;
        }
        $models = $this->option('model');
        $models = is_array($models) && $models !== [] ? $models : config('laravel-mongo-auto-sync.change_streams.models', []);
        $models = array_values(array_filter(is_array($models) ? $models : [], is_string(...)));
        $name = SyncHelper::toString($this->option('name'));

        try {
            $worker = new ChangeStreamWorker($models, $name, fn (string $level, string $message) => $this->report($level, $message, $name));
            if ($this->option('status')) {
                return $this->status($worker);
            }
            // finish the event in progress, store its checkpoint, give the lease up, exit 0
            $this->trap([SIGTERM, SIGINT, SIGQUIT], function (): void {
                $this->stopping = true;
            });
            $result = $worker->run($maxEvents, $timeout, (bool) $this->option('reset'), (bool) $this->option('wait'), fn (): bool => $this->stopping, $memory);
        } catch (ChangeStreamResyncRequiredException $exception) {
            $this->report('error', $exception->getMessage(), $name);

            return self::RESYNC_REQUIRED;
        } catch (Throwable $exception) {
            $this->report('error', $exception->getMessage(), $name);

            return self::FAILURE;
        }
        $this->info(sprintf(
            'Processed %d change events (%d skipped: written by the sync; %d failed: dead-lettered). Stopped: %s.',
            $result['processed'], $result['skipped'], $result['failed'], $result['stopped'],
        ));

        return self::SUCCESS;
    }

    private function status(ChangeStreamWorker $worker): int
    {
        $rows = $worker->status();
        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($rows === []) {
            $this->info('No stream has stored a checkpoint yet.');

            return self::SUCCESS;
        }
        $this->table(
            ['Stream', 'Collections', 'Run by', 'Lease until', 'Last event', 'Checkpoint', 'Lag (s)', 'Failures'],
            array_map(fn (array $row) => [$row['name'], $row['collections'], $row['owner'] ?? '-', $row['lease_until'] ?? '-', $row['event_time'] ?? '-', $row['checkpoint_at'] ?? '-', $row['lag_seconds'] ?? '-', $row['failures']], $rows),
        );

        return self::SUCCESS;
    }

    /**
     * Print a line, and log it on change_streams.log_channel (warnings and errors only, unless log_level is 'info').
     */
    private function report(string $level, string $message, string $name): void
    {
        match ($level) {
            'error' => $this->error($message),
            'warning' => $this->warn($message),
            default => $this->line($message),
        };
        $channel = config('laravel-mongo-auto-sync.change_streams.log_channel');
        if (is_string($channel) && $channel !== '' && ($level !== 'info' || config('laravel-mongo-auto-sync.change_streams.log_level') === 'info')) {
            Log::channel($channel)->log($level, $message, ['stream' => $name]);
        }
    }

    private function positiveInteger(string $option): int|false|null
    {
        $value = $this->option($option);

        return $value === null ? null : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }
}
