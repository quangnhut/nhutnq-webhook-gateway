<?php

namespace App\Http\Resources\V1;

use App\Models\BulkReplay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BulkReplay
 */
class BulkReplayResource extends JsonResource
{
    /**
     * Progress is the percentage of replays created; each one is then delivered like any other delivery.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => match (true) {
                $this->cancelled_at !== null => 'cancelled',
                $this->finished_at !== null => 'finished',
                default => 'running',
            },
            'filters' => (object) $this->filters,
            'total' => $this->total,
            'progress' => $this->progress(),
            'user_id' => $this->user_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
