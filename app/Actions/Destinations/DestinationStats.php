<?php

namespace App\Actions\Destinations;

use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class DestinationStats
{
    /**
     * Success rate and p95 latency of the destination's attempts since the given time. An attempt succeeds when the
     * destination answered with a 2xx status. Both are null when there was no attempt.
     *
     * @return array{attempts: int, success_rate: float|null, p95_ms: int|null}
     */
    public function since(Destination $destination, CarbonInterface $since): array
    {
        $row = DB::table('delivery_attempts')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_attempts.delivery_id')
            ->where('deliveries.team_id', $destination->team_id)
            ->where('deliveries.destination_id', $destination->id)
            ->where('delivery_attempts.attempted_at', '>=', $since)
            ->selectRaw('count(*) as attempts')
            ->selectRaw('count(*) filter (where delivery_attempts.response_status between 200 and 299) as succeeded')
            ->selectRaw('percentile_cont(0.95) within group (order by delivery_attempts.duration_ms) as p95_ms')
            ->first();

        $attempts = (int) $row->attempts;

        return [
            'attempts' => $attempts,
            'success_rate' => $attempts === 0 ? null : round((int) $row->succeeded / $attempts * 100, 1),
            'p95_ms' => $row->p95_ms === null ? null : (int) round((float) $row->p95_ms),
        ];
    }

    /**
     * The destination's most recent attempts that did not get a 2xx answer.
     *
     * @return Collection<int, DeliveryAttempt>
     */
    public function recentFailures(Destination $destination, int $limit = 10): Collection
    {
        return DeliveryAttempt::query()
            ->with('delivery:id,event_id')
            ->whereIn('delivery_id', Delivery::query()
                ->select('id')
                ->where('team_id', $destination->team_id)
                ->where('destination_id', $destination->id))
            ->where(fn ($query) => $query
                ->whereNull('response_status')
                ->orWhereNotBetween('response_status', [200, 299]))
            ->latest('attempted_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
