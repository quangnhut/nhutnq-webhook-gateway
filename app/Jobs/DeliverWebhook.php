<?php

namespace App\Jobs;

use App\Actions\Deliveries\AttemptDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * Retries follow the delivery's own schedule, not the queue's.
     */
    public int $tries = 1;

    public function __construct(public string $deliveryId, public bool $probe = false)
    {
        $this->onQueue('deliveries');
    }

    public function handle(AttemptDelivery $attemptDelivery): void
    {
        $attemptDelivery->handle($this->deliveryId, $this->probe);
    }
}
