<?php

namespace Tests\ChangeStreamFixtures;

use MongoDB\ChangeStream;

/**
 * A change stream that yields given events (the shape the server sends with a typeMap of arrays), then reports
 * $idleToken as its post-batch resume token: the adapter logic runs on a standalone server too.
 */
class FakeChangeStream extends ChangeStream
{
    private int $position = 0;

    /**
     * @param  list<array<string, mixed>>  $events
     */
    public function __construct(private readonly array $events, private readonly mixed $idleToken = null) {}

    public function current(): array|object|null
    {
        return $this->events[$this->position] ?? null;
    }

    public function getResumeToken(): array|object|null
    {
        return $this->valid() ? $this->events[$this->position]['_id'] : $this->idleToken;
    }

    public function key(): ?int
    {
        return $this->valid() ? $this->position : null;
    }

    public function next(): void
    {
        $this->position++;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function valid(): bool
    {
        return isset($this->events[$this->position]);
    }
}
