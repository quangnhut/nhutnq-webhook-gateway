<?php

namespace App\Policies;

use App\Models\PersonalAccessToken;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\ChecksTeamRole;

class PersonalAccessTokenPolicy
{
    use ChecksTeamRole;

    /**
     * Determine whether the user can list, and create, the team's API tokens.
     */
    public function manage(User $user, Team $team): bool
    {
        return $this->canManage($user, $team->id);
    }

    /**
     * Determine whether the user can revoke the token.
     */
    public function delete(User $user, PersonalAccessToken $token): bool
    {
        return $this->canManage($user, $token->team_id);
    }
}
