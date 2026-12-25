<?php

namespace App\Payloads;

use App\Models\Event;

/**
 * Keeps bodies in the events table, in the body column.
 */
class PostgresPayloadStore implements PayloadStore
{
    public function put(Event $event, string $body): void
    {
        $event->body = $body;
        $event->payload_ref = null;
        $event->save();
    }

    public function get(Event $event): ?string
    {
        return $event->body;
    }
}
