<?php

namespace App\Jobs;

use App\Actions\Replays\ReplayDeliveries;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReplayDeliveriesChunk implements ShouldQueue
{
    use Batchable, Queueable;

    /**
     * @param  array<int, string>  $deliveryIds
     */
    public function __construct(public int $teamId, public ?int $userId, public array $deliveryIds) {}

    public function handle(ReplayDeliveries $replayDeliveries): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $replayDeliveries->handle($this->teamId, $this->userId, $this->deliveryIds);
    }
}
