<?php

namespace App\Actions\Destinations;

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Models\Destination;
use Illuminate\Database\Eloquent\Collection;

/**
 * After a circuit closes, send the deliveries that waited for it a few per second,
 * oldest first, so the recovering destination is not flooded.
 */
class ReleaseWaitingDeliveriesAction
{
    public function handle(string $destinationId): void
    {
        $destination = Destination::query()->find($destinationId);

        if ($destination === null) {
            return;
        }

        $perSecond = $destination->rate_limit_per_second ?? config('gateway.circuit_release_per_second');
        $released = 0;
        $releasedAt = now();

        Delivery::query()
            ->where('destination_id', $destination->id)
            ->where('status', DeliveryStatus::Pending)
            ->orderBy('created_at')
            ->orderBy('id')
            ->select(['id', 'is_replay'])
            ->chunk(500, function (Collection $deliveries) use ($perSecond, $releasedAt, &$released) {
                $bySecond = [];

                foreach ($deliveries as $delivery) {
                    $bySecond[intdiv($released++, $perSecond)][] = $delivery;
                }

                foreach ($bySecond as $second => $group) {
                    $sendAt = $releasedAt->copy()->addSeconds($second);

                    // The sweep goes by next_attempt_at, so it does not send these early.
                    Delivery::query()->whereKey(array_map(fn (Delivery $delivery) => $delivery->id, $group))->update(['next_attempt_at' => $sendAt]);

                    foreach ($group as $delivery) {
                        DeliverWebhook::forDelivery($delivery)->delay($sendAt);
                    }
                }
            });
    }
}
