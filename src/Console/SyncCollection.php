<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Arr;
use OfflineAgency\MongoAutoSync\Eloquent\Model;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Outbox\DurableSync;
use ReflectionClass;

class SyncCollection extends Command
{
    protected $signature = 'mongo-sync:sync-collection {model}
        {--dry-run : Count the SyncTargetJobs the command would dispatch, without dispatching them}';

    protected $description = 'Sync relationships for a collection';

    public function handle(): int
    {
        $modelClass = $this->argument('model');
        if (! is_string($modelClass) || (! class_exists($modelClass) && ! interface_exists($modelClass))) {
            $className = is_string($modelClass) ? $modelClass : (is_null($modelClass) ? 'null' : gettype($modelClass));
            $this->error("Class $className does not exist.");

            return self::FAILURE;
        }
        // Validated before anything is instantiated: any other class would only fail later, halfway through.
        if (! is_subclass_of($modelClass, EloquentModel::class) || ! (new ReflectionClass($modelClass))->isInstantiable()) {
            $this->error("Class $modelClass is not an Eloquent model.");

            return self::FAILURE;
        }

        /** @var Model $model */
        $model = new $modelClass;
        $count = $model->count();
        $bar = $this->output->createProgressBar($count);

        $dryRun = $this->option('dry-run') === true;
        $jobs = 0;
        $model::chunk(100, function ($items) use ($bar, $dryRun, &$jobs) {
            foreach ($items as $item) {
                if (method_exists($item, 'getMongoRelation')) {
                    /** @var MDModel $item */
                    $relations = $item->getMongoRelation();
                    foreach ($relations as $method => $relation) {
                        if (SyncHelper::hasTarget($relation)) {
                            $jobs++;
                            if (! $dryRun) {
                                DurableSync::dispatchFor($item, $method, $relation, SyncHelper::refIds(Arr::get($item->getAttributes(), $method)), [], 'repair');
                            }
                        }
                    }
                }
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info($dryRun ? "Dry run: {$jobs} sync jobs would be dispatched; nothing was dispatched." : 'Sync dispatching complete.');

        return self::SUCCESS;
    }
}
