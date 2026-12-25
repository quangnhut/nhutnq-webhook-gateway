<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An event was received and routed. Broadcast on the team's private channel, from the queue, so a broadcast
 * server that is down never fails ingest or routing.
 */
class EventReceived implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $teamId, public string $eventId) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('team.'.$this->teamId)];
    }

    public function broadcastAs(): string
    {
        return 'event.received';
    }

    /**
     * @return array{id: string}
     */
    public function broadcastWith(): array
    {
        return ['id' => $this->eventId];
    }
}
