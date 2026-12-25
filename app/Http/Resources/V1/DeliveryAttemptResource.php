<?php

namespace App\Http\Resources\V1;

use App\Models\DeliveryAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DeliveryAttempt
 */
class DeliveryAttemptResource extends JsonResource
{
    /**
     * The request headers were stored with custom header values redacted.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'attempt_number' => $this->attempt_number,
            'attempted_at' => $this->attempted_at->toIso8601String(),
            'request_headers' => $this->request_headers,
            'response_status' => $this->response_status,
            'response_headers' => $this->response_headers,
            'response_body_snippet' => $this->response_body_snippet,
            'duration_ms' => $this->duration_ms,
            'error' => $this->error,
        ];
    }
}
