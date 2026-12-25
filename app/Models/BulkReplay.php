<?php

namespace App\Models;

use App\Concerns\BelongsToTeam;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;

/**
 * @property string $id
 * @property int $team_id
 * @property int|null $user_id
 * @property array{source_id?: string|null, destination_id?: string|null, status?: string|null, from?: string|null, to?: string|null} $filters
 * @property int $total
 * @property string|null $batch_id
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'filters', 'total', 'batch_id', 'cancelled_at', 'finished_at'])]
class BulkReplay extends Model
{
    use BelongsToTeam, HasUlids;

    /**
     * Get the user who started it.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the job batch that creates the replays.
     */
    public function batch(): ?Batch
    {
        return $this->batch_id === null ? null : Bus::findBatch($this->batch_id);
    }

    /**
     * Get the share of the replays created so far, from 0 to 100.
     */
    public function progress(): int
    {
        return $this->finished_at !== null && $this->cancelled_at === null ? 100 : ($this->batch()?->progress() ?? 0);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'cancelled_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
