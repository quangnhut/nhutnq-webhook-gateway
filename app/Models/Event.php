<?php

namespace App\Models;

use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $team_id
 * @property string $source_id
 * @property string $idempotency_key
 * @property string $method
 * @property array<string, mixed> $headers
 * @property string $body
 * @property string|null $content_type
 * @property int $size_bytes
 * @property string|null $source_ip
 * @property string|null $payload_ref
 * @property Carbon $received_at
 * @property-read Team $team
 * @property-read Source $source
 * @property-read Collection<int, Delivery> $deliveries
 */
#[Fillable(['source_id', 'idempotency_key', 'method', 'headers', 'body', 'content_type', 'size_bytes', 'source_ip', 'payload_ref', 'received_at'])]
#[WithoutTimestamps]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory, HasUlids;

    /**
     * Get the team that owns the event.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the source that received the event.
     *
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    /**
     * Get the deliveries of this event.
     *
     * @return HasMany<Delivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'received_at' => 'datetime',
        ];
    }
}
