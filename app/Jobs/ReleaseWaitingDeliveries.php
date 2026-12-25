<?php

namespace App\Jobs;

use App\Actions\Destinations\ReleaseWaitingDeliveriesAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReleaseWaitingDeliveries implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $destinationId)
    {
        $this->onQueue('deliveries');
    }

    public function handle(ReleaseWaitingDeliveriesAction $releaseWaitingDeliveries): void
    {
        $releaseWaitingDeliveries->handle($this->destinationId);
    }
}
