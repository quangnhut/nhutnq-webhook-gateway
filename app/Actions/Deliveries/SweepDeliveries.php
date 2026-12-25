<?php

namespace App\Actions\Deliveries;

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keep deliveries moving when queue jobs are lost, for example when Redis loses its data.
 */
class SweepDeliveries
{
    /**
     * How late a delivery may be before its job is assumed lost.
     */
    private const OVERDUE_SECONDS = 120;

    /**
     * How long past its destination's timeout an attempt may run before its worker is assumed dead.
     */
    private const STUCK_GRACE_SECONDS = 300;

    public function __construct(private FinishAttempt $finishAttempt) {}

    /**
     * @return array{requeued: int, unstuck: int}
     */
    public function handle(): array
    {
        return ['requeued' => $this->requeueOverdue(), 'unstuck' => $this->finishStuckAttempts()];
    }

    /**
     * Queue again the deliveries that should have been sent more than two minutes ago.
     */
    private function requeueOverdue(): int
    {
        $count = 0;

        Delivery::query()
            ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::RetryScheduled])
            ->whereRaw('coalesce(next_attempt_at, created_at) < ?', [now()->subSeconds(self::OVERDUE_SECONDS)])
            ->whereHas('destination', fn (Builder $query) => $query->where('status', DestinationStatus::Active))
            ->select(['id', 'is_replay'])
            ->chunkById(500, function ($deliveries) use (&$count) {
                // Due now, so the next sweeps leave them to the new jobs for two minutes.
                Delivery::query()->whereKey($deliveries->modelKeys())->update(['next_attempt_at' => now()]);

                foreach ($deliveries as $delivery) {
                    DeliverWebhook::forDelivery($delivery);
                }

                $count += $deliveries->count();
            });

        return $count;
    }

    /**
     * Record an attempt whose worker stopped mid-request as failed, so the usual retry
     * rules apply and a delivery that keeps crashing workers ends at max_attempts.
     */
    private function finishStuckAttempts(): int
    {
        $count = 0;

        $candidates = Delivery::query()
            ->where('status', DeliveryStatus::InFlight)
            ->where('updated_at', '<', now()->subSeconds(self::STUCK_GRACE_SECONDS))
            ->pluck('id');

        foreach ($candidates as $id) {
            $count += (int) DB::transaction(function () use ($id) {
                $delivery = Delivery::query()->with('destination')->lockForUpdate()->whereKey($id)->first();

                if ($delivery === null
                    || $delivery->status !== DeliveryStatus::InFlight
                    || $delivery->updated_at?->gt(now()->subSeconds($delivery->destination->timeout_seconds + self::STUCK_GRACE_SECONDS))) {
                    return false;
                }

                $this->finishAttempt->handle($delivery, [
                    'request_headers' => [],
                    'response_status' => null,
                    'response_headers' => null,
                    'response_body_snippet' => null,
                    'duration_ms' => null,
                    'error' => 'The worker stopped before the attempt finished.',
                ], succeeded: false, retryable: true);

                return true;
            });
        }

        return $count;
    }
}
