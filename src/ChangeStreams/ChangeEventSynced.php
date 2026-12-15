<?php

namespace OfflineAgency\MongoAutoSync\ChangeStreams;

/**
 * Fired by mongo-sync:watch once the targets of a change event are written, right before its resume token is
 * stored: a listener that throws stops the adapter without the checkpoint, and the event is processed again on the
 * next start (at-least-once).
 */
final class ChangeEventSynced
{
    /**
     * @param  array<string, mixed>  $event  the change event (typeMap array)
     * @param  class-string  $model  the source model of the event's collection
     */
    public function __construct(public readonly array $event, public readonly string $model) {}
}
