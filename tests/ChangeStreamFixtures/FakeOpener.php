<?php

namespace Tests\ChangeStreamFixtures;

use MongoDB\ChangeStream;
use MongoDB\Database;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamOpener;
use Throwable;

/**
 * Returns a FakeChangeStream (or throws), one outcome per opening (the last one repeats), and records the options the
 * adapter opened the stream with.
 */
class FakeOpener extends ChangeStreamOpener
{
    /**
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $pipeline = [];

    public int $opened = 0;

    /**
     * @var list<ChangeStream|Throwable>
     */
    private array $outcomes;

    /**
     * @param  ChangeStream|Throwable|list<ChangeStream|Throwable>  $outcomes
     */
    public function __construct(ChangeStream|Throwable|array $outcomes)
    {
        $this->outcomes = is_array($outcomes) ? $outcomes : [$outcomes];
    }

    public function open(Database $database, array $pipeline, array $options): ChangeStream
    {
        $this->pipeline = $pipeline;
        $this->options = $options;
        $outcome = $this->outcomes[min($this->opened, count($this->outcomes) - 1)];
        $this->opened++;
        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }
}
