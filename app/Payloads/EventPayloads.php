<?php

namespace App\Payloads;

use App\Models\Event;

/**
 * Reads an event's body from the store that holds it: MongoDB when the event has a payload_ref,
 * otherwise the events table. This works whatever store new events are written to.
 */
class EventPayloads
{
    public function __construct(
        private PostgresPayloadStore $postgres,
        private MongoPayloadStore $mongo,
    ) {}

    /**
     * The event's body, or null when it has expired.
     */
    public function body(Event $event): ?string
    {
        return $event->payload_ref !== null ? $this->mongo->get($event) : $this->postgres->get($event);
    }

    /**
     * The ids of the events whose payload has expired, found without reading any body. Only payloads in
     * MongoDB expire; the events need only their id and payload_ref loaded.
     *
     * @param  iterable<Event>  $events
     * @return array<int, string>
     */
    public function missing(iterable $events): array
    {
        $refs = [];

        foreach ($events as $event) {
            if ($event->payload_ref !== null) {
                $refs[$event->id] = $event->payload_ref;
            }
        }

        return array_keys(array_diff($refs, $this->mongo->stored(array_values($refs))));
    }
}
