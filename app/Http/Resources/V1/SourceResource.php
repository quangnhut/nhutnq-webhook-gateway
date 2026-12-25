<?php

namespace App\Http\Resources\V1;

use App\Models\Source;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Source
 */
class SourceResource extends JsonResource
{
    /**
     * The verifier secret is never returned: only whether one is set.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'ingest_url' => $this->ingestUrl(),
            'verifier' => $this->verifier->value,
            'has_verifier_secret' => $this->verifier_secret !== null,
            'idempotency_header' => $this->idempotency_header,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
