<?php

namespace App\Concerns;

use App\Models\Team;
use App\Support\CurrentTeam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Limits every query to the current team and fills in team_id on create.
 *
 * Without a current team (queue jobs, console commands) no filter is applied,
 * so code running there must scope its own queries. Policies are the second check.
 */
trait BelongsToTeam
{
    /**
     * Boot the trait.
     */
    public static function bootBelongsToTeam(): void
    {
        static::addGlobalScope('team', function (Builder $query): void {
            $teamId = app(CurrentTeam::class)->id();

            if ($teamId !== null) {
                $query->where($query->qualifyColumn('team_id'), $teamId);
            }
        });

        static::creating(function (Model $model): void {
            if ($model->getAttribute('team_id') === null) {
                $model->setAttribute('team_id', app(CurrentTeam::class)->id());
            }
        });
    }

    /**
     * Get the team that owns the model.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
