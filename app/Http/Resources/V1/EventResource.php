<?php

namespace App\Http\Resources\V1;

use App\Models\Event;
use App\Payloads\EventPayloads;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Event
 */
class EventResource extends JsonResource
{
    /**
     * The body and deliveries are only included when the event is shown on its own. A body that is not valid
     * UTF-8 is returned in base64, so the exact bytes survive JSON. An expired payload has a null body and
     * body_encoding.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $body = $this->relationLoaded('deliveries') ? app(EventPayloads::class)->body($this->resource) : null;
        $isText = $body !== null && mb_check_encoding($body, 'UTF-8');

        return [
            'id' => $this->id,
            'source_id' => $this->source_id,
            'idempotency_key' => $this->idempotency_key,
            'method' => $this->method,
            'content_type' => $this->content_type,
            'size_bytes' => $this->size_bytes,
            'source_ip' => $this->source_ip,
            'received_at' => $this->received_at->toIso8601String(),
            'headers' => $this->headers,
            'body' => $this->whenLoaded('deliveries', fn () => match (true) {
                $body === null => null,
                $isText => $body,
                default => base64_encode($body),
            }),
            'body_encoding' => $this->whenLoaded('deliveries', fn () => match (true) {
                $body === null => null,
                $isText => 'utf8',
                default => 'base64',
            }),
            'deliveries' => DeliveryResource::collection($this->whenLoaded('deliveries')),
        ];
    }
}
