<?php

namespace App\Actions\Events;

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Events\EventReceived;
use App\Jobs\DeliverWebhook;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Event;
use App\Payloads\EventPayloads;
use App\Support\EventFilter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Create one delivery for each active connection of the event's source whose filter matches.
 */
class RouteEventAction
{
    public function __construct(
        private EventFilter $filter,
        private EventPayloads $payloads,
    ) {}

    public function handle(string $eventId): void
    {
        $event = Event::query()->find($eventId);

        if ($event === null) {
            return;
        }

        $connections = Connection::query()
            ->where('team_id', $event->team_id)
            ->where('source_id', $event->source_id)
            ->where('is_active', true)
            ->with('destination')
            ->get();

        $body = $this->payloads->body($event);

        foreach ($connections as $connection) {
            if (! $this->filter->matches($connection->filter, $body, $event->headers)) {
                continue;
            }

            try {
                $delivery = DB::transaction(function () use ($event, $connection) {
                    $delivery = new Delivery([
                        'event_id' => $event->id,
                        'destination_id' => $connection->destination_id,
                        'status' => DeliveryStatus::Pending,
                    ]);
                    $delivery->team_id = $event->team_id;
                    $delivery->save();

                    return $delivery;
                });
            } catch (UniqueConstraintViolationException) {
                // Already routed, by an earlier run of this job.
                continue;
            }

            // A paused destination keeps its deliveries pending until it is sent to again.
            if ($connection->destination->status === DestinationStatus::Active) {
                DeliverWebhook::forDelivery($delivery)->afterCommit();
            }
        }

        EventReceived::dispatch($event->team_id, $event->id);
    }
}
