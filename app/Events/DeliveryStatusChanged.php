<?php

namespace App\Events;

use App\Enums\DeliveryStatus;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A delivery moved to a new status. Broadcast on the team's private channel, from the queue, so a broadcast
 * server that is down never fails a delivery.
 */
class DeliveryStatusChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $teamId, public string $deliveryId, public DeliveryStatus $status) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('team.'.$this->teamId)];
    }

    public function broadcastAs(): string
    {
        return 'delivery.status-changed';
    }

    /**
     * @return array{id: string, status: string}
     */
    public function broadcastWith(): array
    {
        return ['id' => $this->deliveryId, 'status' => $this->status->value];
    }
}
