<?php

namespace App\Jobs;

use App\Actions\Deliveries\AttemptDelivery;
use App\Models\Delivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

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

    /**
     * Queue the delivery: replays on the low-priority replays queue, the rest on deliveries.
     */
    public static function forDelivery(Delivery $delivery, bool $probe = false): PendingDispatch
    {
        return self::dispatch($delivery->id, $probe)->onQueue($delivery->is_replay ? 'replays' : 'deliveries');
    }

    public function handle(AttemptDelivery $attemptDelivery): void
    {
        // Replaces ids this job's dispatcher had in its context; AttemptDelivery adds the delivery's event_id.
        Context::forget('event_id');
        Context::add('delivery_id', $this->deliveryId);

        $attemptDelivery->handle($this->deliveryId, $this->probe);
    }
}
