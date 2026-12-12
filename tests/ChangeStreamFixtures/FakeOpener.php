<?php

namespace Tests\ChangeStreamFixtures;

use MongoDB\ChangeStream;
use MongoDB\Database;
use OfflineAgency\MongoAutoSync\ChangeStreams\ChangeStreamOpener;
use Throwable;

/**
 * Returns a FakeChangeStream (or throws), and records the options the adapter opened the stream with.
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

    public function __construct(private readonly ChangeStream|Throwable $stream) {}

    public function open(Database $database, array $pipeline, array $options): ChangeStream
    {
        $this->pipeline = $pipeline;
        $this->options = $options;
        if ($this->stream instanceof Throwable) {
            throw $this->stream;
        }

        return $this->stream;
    }
}
