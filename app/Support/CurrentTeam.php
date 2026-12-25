<?php

namespace App\Support;

use App\Models\Team;
use Illuminate\Container\Attributes\Scoped;
use LogicException;

/**
 * The team named in the current request's URL, set by EnsureTeamMembership.
 *
 * It follows the URL, not users.current_team_id, so two tabs open on two teams
 * never see each other's data. Queue jobs and console commands have no current team.
 */
#[Scoped]
class CurrentTeam
{
    private ?Team $team = null;

    /**
     * Set the current team.
     */
    public function set(Team $team): void
    {
        $this->team = $team;
    }

    /**
     * Get the current team. Only call this where EnsureTeamMembership has run.
     */
    public function get(): Team
    {
        return $this->team ?? throw new LogicException('There is no current team.');
    }

    /**
     * Get the current team's id, if there is one.
     */
    public function id(): ?int
    {
        return $this->team?->id;
    }
}
