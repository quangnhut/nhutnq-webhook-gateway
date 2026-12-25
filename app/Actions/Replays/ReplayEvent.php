<?php

namespace App\Actions\Replays;

use App\Actions\Audit\RecordAudit;
use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Models\User;
use App\Payloads\EventPayloads;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Send an event again as a new delivery. The deliveries it already has are never changed.
 */
class ReplayEvent
{
    public function __construct(
        private RecordAudit $recordAudit,
        private EventPayloads $payloads,
    ) {}

    /**
     * @param  Delivery|null  $replayOf  The delivery being sent again, when there is one.
     *
     * @throws PayloadExpired
     */
    public function handle(Event $event, Destination $destination, User $user, ?Delivery $replayOf = null): Delivery
    {
        if ($destination->team_id !== $event->team_id) {
            throw new InvalidArgumentException('An event can only be replayed to a destination of its own team.');
        }

        if ($this->payloads->missing([$event]) !== []) {
            throw new PayloadExpired(__('This event\'s payload has expired, so it cannot be sent again.'));
        }

        return DB::transaction(function () use ($event, $destination, $user, $replayOf) {
            $replay = new Delivery([
                'event_id' => $event->id,
                'destination_id' => $destination->id,
                'status' => DeliveryStatus::Pending,
                'replay_of_id' => $replayOf?->id,
                'replayed_by_user_id' => $user->id,
                'is_replay' => true,
            ]);
            $replay->team_id = $event->team_id;
            $replay->save();

            if ($replayOf !== null) {
                $this->recordAudit->handle($user, $event->team_id, 'delivery.replayed', $replayOf, ['replay_id' => $replay->id]);
            } else {
                $this->recordAudit->handle($user, $event->team_id, 'event.replayed', $event, ['replay_id' => $replay->id, 'destination_id' => $destination->id]);
            }

            DeliverWebhook::forDelivery($replay)->afterCommit();

            return $replay;
        });
    }
}
