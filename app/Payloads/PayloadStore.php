<?php

namespace App\Payloads;

use App\Models\Event;

/**
 * Keeps the exact body bytes of events.
 */
interface PayloadStore
{
    /**
     * Store the body of the event and save the event. Storing the same event again replaces its body.
     */
    public function put(Event $event, string $body): void;

    /**
     * The body of the event, or null when this store no longer has it.
     */
    public function get(Event $event): ?string;
}
