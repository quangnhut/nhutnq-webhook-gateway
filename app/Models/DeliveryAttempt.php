<?php

namespace App\Models;

use Database\Factories\DeliveryAttemptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $delivery_id
 * @property int $attempt_number
 * @property array<string, mixed> $request_headers
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_headers
 * @property string|null $response_body_snippet
 * @property int|null $duration_ms
 * @property string|null $error
 * @property Carbon $attempted_at
 * @property-read Delivery $delivery
 */
#[Fillable(['delivery_id', 'attempt_number', 'request_headers', 'response_status', 'response_headers', 'response_body_snippet', 'duration_ms', 'error', 'attempted_at'])]
#[WithoutTimestamps]
class DeliveryAttempt extends Model
{
    /** @use HasFactory<DeliveryAttemptFactory> */
    use HasFactory;

    /**
     * Get the delivery this attempt belongs to.
     *
     * @return BelongsTo<Delivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'request_headers' => 'array',
            'response_headers' => 'array',
            'attempted_at' => 'datetime',
        ];
    }
}
