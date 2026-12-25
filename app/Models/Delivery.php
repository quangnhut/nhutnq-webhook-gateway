<?php

namespace App\Models;

use App\Concerns\BelongsToTeam;
use App\Enums\DeliveryStatus;
use Database\Factories\DeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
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
 * @property string $event_id
 * @property string $destination_id
 * @property DeliveryStatus $status
 * @property int $attempt_count
 * @property Carbon|null $next_attempt_at
 * @property int|null $last_status_code
 * @property string|null $last_error
 * @property Carbon|null $delivered_at
 * @property string|null $replay_of_id
 * @property bool $is_replay
 * @property int|null $replayed_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read Event $event
 * @property-read Destination $destination
 * @property-read Collection<int, DeliveryAttempt> $attempts
 * @property-read Delivery|null $replayOf
 * @property-read Collection<int, Delivery> $replays
 * @property-read User|null $replayedBy
 */
#[Fillable(['event_id', 'destination_id', 'status', 'attempt_count', 'next_attempt_at', 'last_status_code', 'last_error', 'delivered_at', 'replay_of_id', 'replayed_by_user_id', 'is_replay'])]
class Delivery extends Model
{
    /** @use HasFactory<DeliveryFactory> */
    use BelongsToTeam, HasFactory, HasUlids;

    /**
     * Get the event being delivered.
     *
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Get the destination the event is delivered to.
     *
     * @return BelongsTo<Destination, $this>
     */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }

    /**
     * Get the HTTP attempts made for this delivery.
     *
     * @return HasMany<DeliveryAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class);
    }

    /**
     * Get the delivery this one sends again.
     *
     * @return BelongsTo<Delivery, $this>
     */
    public function replayOf(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'replay_of_id');
    }

    /**
     * Get the deliveries that send this one again.
     *
     * @return HasMany<Delivery, $this>
     */
    public function replays(): HasMany
    {
        return $this->hasMany(Delivery::class, 'replay_of_id');
    }

    /**
     * Get the user who started this replay.
     *
     * @return BelongsTo<User, $this>
     */
    public function replayedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replayed_by_user_id');
    }

    /**
     * Limit to the deliveries matching the filters of the deliveries page and bulk replays.
     * Empty filters are ignored; the date range is by creation day, both days included.
     *
     * @param  Builder<Delivery>  $query
     * @param  array{source_id?: string|null, destination_id?: string|null, status?: string|null, from?: string|null, to?: string|null}  $filters
     */
    #[Scope]
    protected function matching(Builder $query, array $filters): void
    {
        $query
            ->when($filters['source_id'] ?? null, fn (Builder $query, string $sourceId) => $query
                ->whereIn('event_id', Event::query()->select('id')->where('source_id', $sourceId)))
            ->when($filters['destination_id'] ?? null, fn (Builder $query, string $destinationId) => $query->where('destination_id', $destinationId))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeliveryStatus::class,
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
            'is_replay' => 'boolean',
        ];
    }
}
