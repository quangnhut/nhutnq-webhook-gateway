<?php

namespace App\Actions\Destinations;

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Models\Destination;

/**
 * Test each destination whose circuit has been open for five minutes by sending its
 * oldest waiting delivery. A success closes the circuit (see FinishAttempt).
 */
class ProbeOpenCircuits
{
    private const PROBE_EVERY_SECONDS = 300;

    public function handle(): int
    {
        $probed = 0;

        $destinations = Destination::query()
            ->where('status', DestinationStatus::CircuitOpen)
            ->where('circuit_opened_at', '<=', now()->subSeconds(self::PROBE_EVERY_SECONDS))
            ->get();

        foreach ($destinations as $destination) {
            $delivery = Delivery::query()
                ->where('destination_id', $destination->id)
                ->where('status', DeliveryStatus::Pending)
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if ($delivery !== null) {
                DeliverWebhook::dispatch($delivery->id, probe: true);
                $probed++;
            }
        }

        return $probed;
    }
}
