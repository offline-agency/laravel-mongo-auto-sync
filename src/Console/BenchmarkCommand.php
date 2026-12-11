<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Benchmark;

use function Termwind\render;

class BenchmarkCommand extends Command
{
    protected $signature = 'mongo-sync:benchmark {model} {count=100}
        {--force : Run outside the local and testing environments}';

    protected $description = 'Benchmark MongoDB operations on documents created and removed by the command';

    public function handle(): int
    {
        $modelClass = $this->argument('model');
        $modelClass = is_string($modelClass) ? $modelClass : '';
        $count = $this->argument('count');
        $count = is_numeric($count) ? (int) $count : 0;

        if (! class_exists($modelClass)) {
            $this->error("Class $modelClass does not exist.");

            return self::FAILURE;
        }
        if (! is_subclass_of($modelClass, Model::class)) {
            $this->error("Class $modelClass is not an Eloquent model.");

            return self::FAILURE;
        }

        if ($count < 1) {
            $this->error('The iteration count must be at least 1.');

            return self::FAILURE;
        }
        if (! $this->laravel->environment(['local', 'testing']) && $this->option('force') !== true) {
            $this->error('The benchmark writes to the collection of '.$modelClass.': it runs only in the local and testing environments. Use --force to run it anyway.');

            return self::FAILURE;
        }

        render('<div class="px-1 bg-green-500 text-white">Starting Benchmark...</div>');

        $times = [];
        // Only the documents inserted by this run are read, updated and deleted: existing data is never touched.
        $ids = [];
        $keyName = (new $modelClass)->getKeyName();

        try {
            $times['Insert'] = Benchmark::measure(function () use ($modelClass, $count, &$ids) {
                for ($i = 0; $i < $count; $i++) {
                    $model = new $modelClass;
                    $model->save();
                    $ids[] = $model->getKey();
                }
            });

            $times['Read'] = Benchmark::measure(function () use ($modelClass, $keyName, &$ids) {
                $modelClass::query()->whereIn($keyName, $ids)->get();
            });

            $items = $modelClass::query()->whereIn($keyName, $ids)->get();
            $times['Update'] = Benchmark::measure(function () use ($items) {
                foreach ($items as $item) {
                    $item->touch();
                }
            });

            $times['Delete'] = Benchmark::measure(function () use ($items) {
                foreach ($items as $item) {
                    $item->delete();
                }
            });
        } finally {
            // Also removes what is left when an operation failed halfway.
            $modelClass::query()->whereIn($keyName, $ids)->delete();
        }

        render('<table>
            <thead>
                <tr>
                    <th>Operation</th>
                    <th>Time (ms)</th>
                    <th>Avg (ms)</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Insert</td>
                    <td>'.$times['Insert'].'</td>
                    <td>'.($times['Insert'] / $count).'</td>
                </tr>
                <tr>
                    <td>Read</td>
                    <td>'.$times['Read'].'</td>
                    <td>'.($times['Read'] / $count).'</td>
                </tr>
                <tr>
                    <td>Update</td>
                    <td>'.$times['Update'].'</td>
                    <td>'.($times['Update'] / $count).'</td>
                </tr>
                <tr>
                    <td>Delete</td>
                    <td>'.$times['Delete'].'</td>
                    <td>'.($times['Delete'] / $count).'</td>
                </tr>
            </tbody>
        </table>');

        return self::SUCCESS;
    }
}
