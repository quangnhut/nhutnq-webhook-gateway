<?php

namespace App\Models;

use App\Casts\RawBytes;
use App\Concerns\BelongsToTeam;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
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
 * @property string|null $body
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
    use BelongsToTeam, HasFactory, HasUlids;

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
     * Limit the query to events that match the event list filters. "none" as status means events without deliveries;
     * any other status means events with at least one delivery in that status. The search matches an exact event id
     * or idempotency key.
     *
     * @param  Builder<Event>  $query
     * @param  array{source_id?: string, status?: string, from?: string, to?: string, search?: string}  $filters
     */
    #[Scope]
    protected function matching(Builder $query, array $filters): void
    {
        $query
            ->when($filters['source_id'] ?? null, fn (Builder $query, string $sourceId) => $query->where('source_id', $sourceId))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $status === 'none'
                ? $query->whereDoesntHave('deliveries')
                : $query->whereHas('deliveries', fn (Builder $query) => $query->where('status', $status)))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('received_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('received_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('id', strtolower($search))
                ->orWhere('idempotency_key', $search)));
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
            'body' => RawBytes::class,
            'received_at' => 'datetime',
        ];
    }
}
