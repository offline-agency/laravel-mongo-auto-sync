<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamWorker;
use OfflineAgency\MongoAutoSync\Exceptions\ChangeStreamResyncRequiredException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use Throwable;

/**
 * mongo-sync:watch (experimental): sync the targets of writes made outside the package (raw driver writes, other
 * services, mongosh) from a MongoDB change stream on an allowlist of source models. See docs/4.x/change-streams.md.
 *
 * Exit codes: 0 = stopped by --max-events / --timeout, 1 = configuration, topology or sync error (the failed event
 * is processed again on the next start), 2 = resync required (invalidate, drop / rename, lost resume token, missing
 * pre-image).
 */
class WatchChangeStreams extends Command
{
    public const RESYNC_REQUIRED = 2;

    protected $signature = 'mongo-sync:watch
        {--model=* : Source model class to watch (repeatable; default: laravel-mongo-auto-sync.change_streams.models)}
        {--name=default : Name of the stored checkpoint (one per running adapter)}
        {--max-events= : Stop after this many change events}
        {--timeout= : Stop after this many seconds}
        {--reset : Forget the stored resume token and start from now}';

    protected $description = 'Experimental: sync the targets of external writes from a MongoDB change stream';

    public function handle(): int
    {
        $maxEvents = $this->option('max-events');
        $maxEvents = $maxEvents === null ? null : filter_var($maxEvents, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $timeout = $this->option('timeout');
        $timeout = $timeout === null ? null : filter_var($timeout, FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0]]);
        if ($maxEvents === false || $timeout === false) {
            $this->error('--max-events must be a positive integer and --timeout a number of seconds.');

            return self::FAILURE;
        }
        $models = $this->option('model');
        $models = is_array($models) && $models !== [] ? $models : config('laravel-mongo-auto-sync.change_streams.models', []);
        $models = array_values(array_filter(is_array($models) ? $models : [], is_string(...)));

        try {
            $worker = new ChangeStreamWorker($models, SyncHelper::toString($this->option('name')), fn (string $line) => $this->line($line));
            $result = $worker->run($maxEvents, $timeout, (bool) $this->option('reset'));
        } catch (ChangeStreamResyncRequiredException $exception) {
            $this->error($exception->getMessage());

            return self::RESYNC_REQUIRED;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Processed %d change events (%d skipped: written by the sync).', $result['processed'], $result['skipped']));

        return self::SUCCESS;
    }
}
