<?php

namespace App\Policies;

use App\Models\Destination;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\ChecksTeamRole;

class DestinationPolicy
{
    use ChecksTeamRole;

    /**
     * Determine whether the user can list the team's destinations.
     */
    public function viewAny(User $user, Team $team): bool
    {
        return $this->isMember($user, $team->id);
    }

    /**
     * Determine whether the user can view the destination.
     */
    public function view(User $user, Destination $destination): bool
    {
        return $this->isMember($user, $destination->team_id);
    }

    /**
     * Determine whether the user can create destinations in the team.
     */
    public function create(User $user, Team $team): bool
    {
        return $this->canManage($user, $team->id);
    }

    /**
     * Determine whether the user can update the destination.
     */
    public function update(User $user, Destination $destination): bool
    {
        return $this->canManage($user, $destination->team_id);
    }

    /**
     * Determine whether the user can delete the destination.
     */
    public function delete(User $user, Destination $destination): bool
    {
        return $this->canManage($user, $destination->team_id);
    }
}
