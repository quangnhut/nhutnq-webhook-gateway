<?php

namespace App\Actions\Replays;

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Payloads\EventPayloads;
use Illuminate\Support\Facades\DB;

/**
 * Create a replay of each of the team's deliveries, for a chunk of a bulk replay. Deliveries of events whose
 * payload has expired are skipped, as there is nothing left to send.
 */
class ReplayDeliveries
{
    public function __construct(private EventPayloads $payloads) {}

    /**
     * @param  array<int, string>  $deliveryIds
     */
    public function handle(int $teamId, ?int $userId, array $deliveryIds): void
    {
        $originals = Delivery::query()->where('team_id', $teamId)->whereKey($deliveryIds)->with('event:id,payload_ref')->get();
        $expired = $this->payloads->missing($originals->pluck('event'));
        $originals = $originals->reject(fn (Delivery $original) => in_array($original->event_id, $expired, true));

        DB::transaction(function () use ($originals, $userId) {
            foreach ($originals as $original) {
                $replay = new Delivery([
                    'event_id' => $original->event_id,
                    'destination_id' => $original->destination_id,
                    'status' => DeliveryStatus::Pending,
                    'replay_of_id' => $original->id,
                    'replayed_by_user_id' => $userId,
                    'is_replay' => true,
                ]);
                $replay->team_id = $original->team_id;
                $replay->save();

                DeliverWebhook::forDelivery($replay)->afterCommit();
            }
        });
    }
}
