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
            ->select('id')
            ->chunk(500, function (Collection $deliveries) use ($perSecond, $releasedAt, &$released) {
                $bySecond = [];

                foreach ($deliveries->modelKeys() as $id) {
                    $bySecond[intdiv($released++, $perSecond)][] = $id;
                }

                foreach ($bySecond as $second => $ids) {
                    $sendAt = $releasedAt->copy()->addSeconds($second);

                    // The sweep goes by next_attempt_at, so it does not send these early.
                    Delivery::query()->whereKey($ids)->update(['next_attempt_at' => $sendAt]);

                    foreach ($ids as $id) {
                        DeliverWebhook::dispatch($id)->delay($sendAt);
                    }
                }
            });
    }
}
