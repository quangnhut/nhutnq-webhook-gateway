<?php

namespace App\Actions\Retention;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Delete what is older than the retention period: attempts, finished deliveries, then events that have no
 * deliveries left. Deliveries still waiting to be sent, and so their events, are kept. Rows are deleted
 * a chunk at a time, so no statement holds locks for long. Payloads in MongoDB expire on their own.
 */
class PruneOldRecords
{
    private const CHUNK = 1000;

    /**
     * @return array{attempts: int, deliveries: int, events: int}
     */
    public function handle(): array
    {
        $cutoff = now()->subDays(config('gateway.retention_days'));

        return [
            'attempts' => $this->deleteInChunks(DeliveryAttempt::query()->where('attempted_at', '<', $cutoff)),
            'deliveries' => $this->deleteInChunks(Delivery::query()
                ->whereIn('status', [DeliveryStatus::Succeeded, DeliveryStatus::Failed, DeliveryStatus::Cancelled])
                ->where('created_at', '<', $cutoff)),
            'events' => $this->deleteInChunks(Event::query()
                ->where('received_at', '<', $cutoff)
                ->whereDoesntHave('deliveries')),
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function deleteInChunks(Builder $query): int
    {
        $deleted = 0;

        do {
            $ids = (clone $query)->limit(self::CHUNK)->pluck($query->getModel()->getKeyName());
            $count = $ids->isEmpty() ? 0 : (clone $query)->whereKey($ids->all())->delete();
            $deleted += $count;
        } while ($ids->count() === self::CHUNK);

        return $deleted;
    }
}
