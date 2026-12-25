<?php

namespace App\Actions\Payloads;

use App\Models\Event;
use App\Payloads\MongoPayloadStore;
use Illuminate\Support\Facades\DB;

/**
 * Move one event's body from the events table to MongoDB. The body is only removed from the events table
 * once the copy read back from MongoDB has the same sha256, all in one transaction, so stopping at any
 * point loses nothing and running it again is safe.
 */
class MovePayloadToMongo
{
    public function __construct(private MongoPayloadStore $mongo) {}

    /**
     * @return bool Whether the body was moved: false when the event has no body in the events table (any more).
     *
     * @throws PayloadMismatch
     */
    public function handle(string $eventId): bool
    {
        return DB::transaction(function () use ($eventId) {
            $event = Event::query()->whereKey($eventId)->whereNull('payload_ref')->lockForUpdate()->first();

            if ($event === null || $event->body === null) {
                return false;
            }

            $body = $event->body;
            $this->mongo->put($event, $body);

            if (! hash_equals(hash('sha256', $body), hash('sha256', (string) $this->mongo->get($event)))) {
                throw new PayloadMismatch("The body of event {$event->id} read back from MongoDB does not match.");
            }

            $event->body = null;
            $event->save();

            return true;
        });
    }
}
