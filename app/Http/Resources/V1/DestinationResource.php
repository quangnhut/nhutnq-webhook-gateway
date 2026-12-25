<?php

namespace App\Http\Resources\V1;

use App\Models\Destination;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Destination
 */
class DestinationResource extends JsonResource
{
    /**
     * The signing secrets and custom header values are never returned: only the header names.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'http_method' => $this->http_method->value,
            'custom_header_names' => array_keys($this->custom_headers ?? []),
            'timeout_seconds' => $this->timeout_seconds,
            'max_attempts' => $this->max_attempts,
            'rate_limit_per_second' => $this->rate_limit_per_second,
            'status' => $this->status->value,
            'consecutive_failures' => $this->consecutive_failures,
            'circuit_opened_at' => $this->circuit_opened_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
