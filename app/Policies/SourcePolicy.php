<?php

namespace App\Policies;

use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\ChecksTeamRole;

class SourcePolicy
{
    use ChecksTeamRole;

    /**
     * Determine whether the user can list the team's sources.
     */
    public function viewAny(User $user, Team $team): bool
    {
        return $this->isMember($user, $team->id);
    }

    /**
     * Determine whether the user can view the source.
     */
    public function view(User $user, Source $source): bool
    {
        return $this->isMember($user, $source->team_id);
    }

    /**
     * Determine whether the user can create sources in the team.
     */
    public function create(User $user, Team $team): bool
    {
        return $this->canManage($user, $team->id);
    }

    /**
     * Determine whether the user can update the source.
     */
    public function update(User $user, Source $source): bool
    {
        return $this->canManage($user, $source->team_id);
    }

    /**
     * Determine whether the user can delete the source.
     */
    public function delete(User $user, Source $source): bool
    {
        return $this->canManage($user, $source->team_id);
    }
}
