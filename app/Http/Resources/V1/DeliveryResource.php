<?php

namespace App\Http\Resources\V1;

use App\Models\Delivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Delivery
 */
class DeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'destination_id' => $this->destination_id,
            'status' => $this->status->value,
            'attempt_count' => $this->attempt_count,
            'next_attempt_at' => $this->next_attempt_at?->toIso8601String(),
            'last_status_code' => $this->last_status_code,
            'last_error' => $this->last_error,
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'is_replay' => $this->is_replay,
            'replay_of_id' => $this->replay_of_id,
            'replayed_by_user_id' => $this->replayed_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'attempts' => DeliveryAttemptResource::collection($this->whenLoaded('attempts')),
        ];
    }
}
