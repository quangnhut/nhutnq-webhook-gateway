<?php

namespace App\Policies\Concerns;

use App\Enums\TeamPermission;
use App\Models\User;

trait ChecksTeamRole
{
    /**
     * Determine whether the user is a member of the team with the given id.
     */
    protected function isMember(User $user, int $teamId): bool
    {
        return $user->teamMemberships()->where('team_id', $teamId)->exists();
    }

    /**
     * Determine whether the user may create, change and delete the team's webhook setup.
     */
    protected function canManage(User $user, int $teamId): bool
    {
        return $user->teamMemberships()->where('team_id', $teamId)->first()
            ?->role->hasPermission(TeamPermission::ManageWebhooks) ?? false;
    }
}
