<?php

namespace OfflineAgency\MongoAutoSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Benchmark;
use MongoDB\BSON\Document;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Laravel\Connection as MongoConnection;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

use function Termwind\render;

class BenchmarkCommand extends Command
{
    protected $signature = 'mongo-sync:benchmark {model} {count=100}
        {--payload=0 : Bytes of filler text stored in each inserted document (benchmark_payload); 0 = only what the model sets on save()}
        {--force : Run outside the local and testing environments}';

    protected $description = 'CRUD diagnostic: time insert, batched read, update and delete of documents the command creates and removes (not a comparative benchmark)';

    /** Where the reproducible comparative benchmark (MongoDB vs SQL, raw results) lives. */
    public const COMPARATIVE_BENCHMARK = 'offline-agency/laravel-mongodb-blog';

    /** Largest --payload: well below MongoDB's 16 MiB document limit. */
    public const MAX_PAYLOAD = 1048576;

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
        $payload = $this->option('payload');
        if (! is_string($payload) || ! ctype_digit($payload) || (int) $payload > self::MAX_PAYLOAD) {
            $this->error('The --payload option must be a number of bytes between 0 and '.self::MAX_PAYLOAD.'.');

            return self::FAILURE;
        }
        $payload = (int) $payload;
        if (! $this->laravel->environment(['local', 'testing']) && $this->option('force') !== true) {
            $this->error('The benchmark writes to the collection of '.$modelClass.': it runs only in the local and testing environments. Use --force to run it anyway.');

            return self::FAILURE;
        }

        $model = new $modelClass;
        $connection = $model->getConnection();
        if (! $connection instanceof MongoConnection) {
            $this->error("Class $modelClass is not stored in MongoDB: the benchmark measures MongoDB operations.");

            return self::FAILURE;
        }
        $keyName = $model->getKeyName();
        if (! in_array($keyName, ['id', '_id'], true)) {
            // its own update and delete select the document by that key, which may also match documents the run did
            // not insert (another tenant's document with the same key, for example)
            $this->error("Class $modelClass is keyed by '$keyName', not by the document _id: the benchmark cannot limit the model's own update and delete to the documents it inserts.");

            return self::FAILURE;
        }

        render('<div class="px-1 bg-green-500 text-white">Starting CRUD diagnostic...</div>');
        $this->line(sprintf(
            'CRUD diagnostic of %s: %d documents, %s. It times this application against this server; it is not a comparative benchmark (see %s).',
            $modelClass,
            $count,
            $payload === 0 ? 'with only the fields the model sets on save() (no payload)' : "each with a {$payload}-byte benchmark_payload field",
            self::COMPARATIVE_BENCHMARK,
        ));

        $times = [];
        // Only the documents inserted by this run are read, updated and deleted: they are identified by the exact
        // _id values the driver sent in the insert commands that succeeded (typed: an ObjectId never matches its
        // hexadecimal-string twin), never by the model key and never without the model's global scopes.
        // The insert commands name the physical collection (with the connection's table prefix) and its database.
        $collection = $connection->getCollection($model->getTable());
        $recorder = self::insertedIdRecorder($collection->getDatabaseName(), $collection->getCollectionName());
        /** @var list<array{0: Model, 1: int, 2: int}> $saves each saved model, with the ids recorded during its save() */
        $saves = [];
        /** @var list<mixed> $ids */
        $ids = [];

        try {
            $connection->getClient()?->addSubscriber($recorder);
            try {
                $filler = str_repeat('x', $payload);
                $times['Insert'] = Benchmark::measure(function () use ($modelClass, $count, $recorder, &$saves, $filler) {
                    for ($i = 0; $i < $count; $i++) {
                        $item = new $modelClass;
                        if ($filler !== '') {
                            $item->setAttribute('benchmark_payload', $filler);
                        }
                        $from = count($recorder->ids);
                        if ($item->save()) {
                            $saves[] = [$item, $from, count($recorder->ids)];
                        }
                    }
                });
            } finally {
                $connection->getClient()?->removeSubscriber($recorder);
                // The run's own documents (also when a save() failed halfway): for each save(), the recorded _id
                // equal (same BSON type and value) to the key the saved model holds. What a model listener inserted
                // into the collection during that save() is not the run's: it is never read, written or removed.
                foreach ($saves as [$item, $from, $to]) {
                    $own = self::ownId($item, array_slice($recorder->ids, $from, $to - $from));
                    if ($own !== null) {
                        $ids[] = $own[0];
                    }
                }
            }
            if (count($ids) < count($saves)) {
                // the documents whose _id was not recorded can be neither benchmarked nor cleaned up
                $this->error('The benchmark recorded the _id of '.count($ids).' of the '.count($saves).' documents saved in '
                    .$collection->getDatabaseName().'.'.$collection->getCollectionName().': the others cannot be '
                    .'identified, so they cannot be cleaned up and are left in the collection. No benchmark is reported.');

                return self::FAILURE;
            }

            $times['Read'] = Benchmark::measure(function () use ($modelClass, $ids) {
                foreach (array_chunk($ids, IdBatch::CHUNK_IDS) as $chunk) {
                    self::whereExactId($modelClass::query(), $chunk)->get();
                }
            });

            /** @var list<array{0: mixed, 1: Model}> $items */
            $items = [];
            foreach ($ids as $id) {
                $item = self::whereExactId($modelClass::query(), [$id])->first();
                if ($item instanceof Model) {
                    $items[] = [$id, $item];
                }
            }

            $times['Update'] = Benchmark::measure(function () use ($items) {
                foreach ($items as [$id, $item]) {
                    self::pinned($id, $item, fn (Model $item) => $item->touch());
                }
            });

            $times['Delete'] = Benchmark::measure(function () use ($items) {
                foreach ($items as [$id, $item]) {
                    self::pinned($id, $item, fn (Model $item) => $item->delete());
                }
            });
        } finally {
            // Also removes what is left when an operation failed halfway, and what a SoftDeletes model only trashed:
            // a physical delete on the collection, by exact _id, of the documents this run inserted.
            // Inside an active transaction the documents exist only in its session: the cleanup runs in it.
            $session = $connection->getSession();
            foreach (array_chunk($ids, IdBatch::CHUNK_IDS) as $chunk) {
                $collection->deleteMany(self::exactIdFilter($chunk), $session === null ? [] : ['session' => $session]);
            }
        }

        $rows = self::rows($times, [
            'Insert' => $count,
            'Read' => count(array_chunk($ids, IdBatch::CHUNK_IDS)),
            'Update' => count($items),
            'Delete' => count($items),
        ]);
        $body = '';
        foreach ($rows as [$operation, $operations, $total, $average]) {
            $body .= '<tr><td>'.$operation.'</td><td>'.$operations.'</td><td>'.$total.'</td><td>'.($average ?? 'n/a').'</td></tr>';
        }
        render('<table>
            <thead>
                <tr>
                    <th>Operation</th>
                    <th>Operations</th>
                    <th>Total (ms)</th>
                    <th>Avg per operation (ms)</th>
                </tr>
            </thead>
            <tbody>'.$body.'</tbody>
        </table>');
        $this->line('Read (batched): one query per chunk of up to '.IdBatch::CHUNK_IDS.' documents; its average is per query, not per document. Insert, Update and Delete: one operation per document.');

        return self::SUCCESS;
    }

    /**
     * The rows of the report: the operation, the number of operations it timed, the total and the average per
     * operation (null when nothing ran). Read is one query per chunk of up to IdBatch::CHUNK_IDS documents: its average
     * is per query, not per document.
     *
     * @param  array<string, float>  $times  total milliseconds by operation
     * @param  array<string, int>  $operations  operations timed, by operation
     * @return list<array{0: string, 1: int, 2: float, 3: float|null}>
     */
    public static function rows(array $times, array $operations): array
    {
        $rows = [];
        foreach ($operations as $operation => $count) {
            $total = $times[$operation] ?? 0.0;
            $label = $operation === 'Read' ? 'Read (batched)' : $operation;
            $rows[] = [$label, $count, $total, $count > 0 ? $total / $count : null];
        }

        return $rows;
    }

    /**
     * A filter on the documents whose _id is exactly one of $ids: same BSON type, and a string compared
     * case-sensitively whatever collation applies (SyncHelper::exactValues()).
     *
     * @param  list<mixed>  $ids
     * @return array<string, mixed>
     */
    private static function exactIdFilter(array $ids): array
    {
        return ['$and' => [['_id' => ['$in' => $ids]], ['_id' => ['$in' => SyncHelper::exactValues($ids)]]]];
    }

    /**
     * The recorded _id, among $recorded, that is exactly the key the saved $item holds (compared as BSON: an ObjectId
     * never equals its hexadecimal-string twin), wrapped in a list; null when none is.
     *
     * @param  list<mixed>  $recorded
     * @return array{0: mixed}|null
     */
    private static function ownId(Model $item, array $recorded): ?array
    {
        $attributes = $item->getAttributes();
        // a model without a key (nothing inserted for it) matches nothing: the recorder keeps no null _id
        $key = $attributes[$item->getKeyName()] ?? $attributes['id'] ?? $attributes['_id'] ?? null;
        $bson = (string) Document::fromPHP(['v' => $key]);
        foreach ($recorded as $id) {
            if ((string) Document::fromPHP(['v' => $id]) === $bson) {
                return [$id];
            }
        }

        return null;
    }

    /**
     * @template TBuilder of Builder<covariant Model>
     *
     * @param  TBuilder  $query
     * @param  list<mixed>  $ids
     * @return TBuilder
     */
    private static function whereExactId(Builder $query, array $ids): Builder
    {
        $query->getQuery()->wheres[] = ['type' => 'raw', 'sql' => self::exactIdFilter($ids), 'boolean' => 'and'];

        return $query;
    }

    /**
     * Run a write of the model $item pinned to the document stored with exactly $id. An MDModel adds the exact
     * _id filter to its own update / delete query (and fails if it matches nothing); another laravel-mongodb model
     * is keyed by its _id already (checked in handle()).
     *
     * @param  callable(Model): mixed  $write
     */
    private static function pinned(mixed $id, Model $item, callable $write): void
    {
        if ($item instanceof MDModel) {
            $item->withWriteConstraint(self::whereExactId($item->newQueryWithoutScopes(), [$id]), $write);
        } else {
            $write($item);
        }
    }

    /**
     * A command subscriber that records the _id of every document inserted in $database.$collection by an insert
     * command that succeeded. An ordered insert stops at its first write error: the documents from that one on
     * were not inserted (a duplicate _id names a document the run did not create).
     *
     * @return CommandSubscriber&object{ids: list<mixed>}
     */
    private static function insertedIdRecorder(string $database, string $collection): CommandSubscriber
    {
        return new class($database, $collection) implements CommandSubscriber
        {
            /** @var list<mixed> */
            public array $ids = [];

            /** @var array<string, list<mixed>> */
            private array $pending = [];

            public function __construct(private readonly string $database, private readonly string $collection) {}

            public function commandStarted(CommandStartedEvent $event): void
            {
                $command = $event->getCommand();
                if ($event->getCommandName() === 'insert' && $event->getDatabaseName() === $this->database && ($command->insert ?? null) === $this->collection) {
                    $documents = is_array($command->documents ?? null) ? $command->documents : [];
                    $this->pending[$event->getRequestId()] = array_values(array_map(fn (mixed $document) => is_object($document) ? ($document->_id ?? null) : null, $documents));
                }
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
                $ids = $this->pending[$event->getRequestId()] ?? [];
                unset($this->pending[$event->getRequestId()]);
                $reply = $event->getReply();
                $errors = array_map(fn (mixed $error) => is_object($error) && is_int($error->index ?? null) ? $error->index : 0, is_array($reply->writeErrors ?? null) ? $reply->writeErrors : []);
                foreach (array_slice($ids, 0, $errors === [] ? count($ids) : min($errors)) as $id) {
                    if ($id !== null) {
                        $this->ids[] = $id;
                    }
                }
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
                // a failed insert command inserted nothing
                unset($this->pending[$event->getRequestId()]);
            }
        };
    }
}
