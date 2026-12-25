<?php

namespace App\Actions\Dashboard;

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Team;
use Illuminate\Support\Facades\Cache;

class TeamStats
{
    /**
     * How long the stats are kept in the cache, in seconds.
     */
    public const CACHE_SECONDS = 30;

    /**
     * Today's events and delivery success rate, and the destinations that are failing, cached for 30 seconds.
     * The success rate counts deliveries that finished today; it is null when none did.
     *
     * @return array{events_today: int, success_rate: float|null, failing_destinations: array<int, array{id: string, name: string, status: string, consecutive_failures: int}>}
     */
    public function handle(Team $team): array
    {
        return Cache::remember("team-stats:{$team->id}", self::CACHE_SECONDS, function () use ($team) {
            $today = now()->startOfDay();

            $finished = Delivery::query()
                ->where('team_id', $team->id)
                ->whereIn('status', [DeliveryStatus::Succeeded, DeliveryStatus::Failed])
                ->where('updated_at', '>=', $today)
                ->toBase()
                ->selectRaw('count(*) as finished')
                ->selectRaw('count(*) filter (where status = ?) as succeeded', [DeliveryStatus::Succeeded->value])
                ->first();

            return [
                'events_today' => Event::query()->where('team_id', $team->id)->where('received_at', '>=', $today)->count(),
                'success_rate' => (int) $finished->finished === 0 ? null : round((int) $finished->succeeded / (int) $finished->finished * 100, 1),
                'failing_destinations' => Destination::query()
                    ->where('team_id', $team->id)
                    ->where(fn ($query) => $query
                        ->where('status', DestinationStatus::CircuitOpen)
                        ->orWhere('consecutive_failures', '>', 0))
                    ->orderByDesc('consecutive_failures')
                    ->orderBy('name')
                    ->get(['id', 'name', 'status', 'consecutive_failures'])
                    ->map(fn (Destination $destination) => [
                        'id' => $destination->id,
                        'name' => $destination->name,
                        'status' => $destination->status->value,
                        'consecutive_failures' => $destination->consecutive_failures,
                    ])
                    ->all(),
            ];
        });
    }
}
