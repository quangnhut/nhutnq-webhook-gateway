<?php

namespace App\Actions\Deliveries;

use App\Actions\Audit\RecordAudit;
use App\Enums\DeliveryStatus;
use App\Events\DeliveryStatusChanged;
use App\Models\Delivery;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Cancel the team's deliveries that are still waiting to be sent. Others are left as they are.
 */
class CancelDeliveries
{
    public function __construct(private RecordAudit $recordAudit) {}

    /**
     * @param  array<int, string>  $deliveryIds
     * @return int The number of deliveries cancelled.
     */
    public function handle(Team $team, User $user, array $deliveryIds): int
    {
        return DB::transaction(function () use ($team, $user, $deliveryIds) {
            // Locking waits for a worker that is claiming one of them, so it is not sent after this.
            $ids = Delivery::query()
                ->where('team_id', $team->id)
                ->whereKey($deliveryIds)
                ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::RetryScheduled])
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($ids === []) {
                return 0;
            }

            Delivery::query()->whereKey($ids)->update(['status' => DeliveryStatus::Cancelled, 'next_attempt_at' => null]);

            foreach ($ids as $id) {
                DeliveryStatusChanged::dispatch($team->id, $id, DeliveryStatus::Cancelled);
            }

            $this->recordAudit->handle($user, $team->id, 'deliveries.cancelled', meta: ['delivery_ids' => $ids]);

            return count($ids);
        });
    }
}
