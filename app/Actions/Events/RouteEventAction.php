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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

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
        $matching = $connections->filter(fn (Connection $connection) => $this->filter->matches($connection->filter, $body, $event->headers));

        foreach ($this->createDeliveries($event, $matching) as $delivery) {
            // A paused destination keeps its deliveries pending until it is sent to again.
            if ($matching->firstWhere('destination_id', $delivery->destination_id)?->destination->status === DestinationStatus::Active) {
                DeliverWebhook::forDelivery($delivery)->afterCommit();
            }
        }

        EventReceived::dispatch($event->team_id, $event->id);
    }

    /**
     * Create a pending delivery for each connection, in one statement and one commit: every commit waits for
     * the disk. A destination that already has this event's delivery, from an earlier run of this job, is
     * skipped by the unique index.
     *
     * @param  EloquentCollection<int, Connection>  $connections
     * @return EloquentCollection<int, Delivery> The deliveries created now.
     */
    private function createDeliveries(Event $event, EloquentCollection $connections): EloquentCollection
    {
        if ($connections->isEmpty()) {
            return new EloquentCollection;
        }

        $now = now();
        $rows = $connections->map(fn (Connection $connection) => [
            'id' => (new Delivery)->newUniqueId(),
            'team_id' => $event->team_id,
            'event_id' => $event->id,
            'destination_id' => $connection->destination_id,
            'status' => DeliveryStatus::Pending->value,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        Delivery::query()->insertOrIgnore($rows);

        return Delivery::query()->whereKey(array_column($rows, 'id'))->get();
    }
}
