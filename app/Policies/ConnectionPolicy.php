<?php

namespace App\Policies;

use App\Models\Connection;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\ChecksTeamRole;

class ConnectionPolicy
{
    use ChecksTeamRole;

    /**
     * Determine whether the user can list the team's connections.
     */
    public function viewAny(User $user, Team $team): bool
    {
        return $this->isMember($user, $team->id);
    }

    /**
     * Determine whether the user can view the connection.
     */
    public function view(User $user, Connection $connection): bool
    {
        return $this->isMember($user, $connection->team_id);
    }

    /**
     * Determine whether the user can create connections in the team.
     */
    public function create(User $user, Team $team): bool
    {
        return $this->canManage($user, $team->id);
    }

    /**
     * Determine whether the user can update the connection.
     */
    public function update(User $user, Connection $connection): bool
    {
        return $this->canManage($user, $connection->team_id);
    }

    /**
     * Determine whether the user can delete the connection.
     */
    public function delete(User $user, Connection $connection): bool
    {
        return $this->canManage($user, $connection->team_id);
    }
}
