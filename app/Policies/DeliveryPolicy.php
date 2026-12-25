<?php

namespace App\Policies;

use App\Models\Delivery;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\ChecksTeamRole;

class DeliveryPolicy
{
    use ChecksTeamRole;

    /**
     * Determine whether the user can list the team's deliveries.
     */
    public function viewAny(User $user, Team $team): bool
    {
        return $this->isMember($user, $team->id);
    }

    /**
     * Determine whether the user can view the delivery.
     */
    public function view(User $user, Delivery $delivery): bool
    {
        return $this->isMember($user, $delivery->team_id);
    }

    /**
     * Determine whether the user can send the delivery again.
     */
    public function replay(User $user, Delivery $delivery): bool
    {
        return $this->canManage($user, $delivery->team_id);
    }

    /**
     * Determine whether the user can cancel the team's waiting deliveries and start bulk replays.
     */
    public function manage(User $user, Team $team): bool
    {
        return $this->canManage($user, $team->id);
    }
}
