<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\ChecksTeamRole;

class EventPolicy
{
    use ChecksTeamRole;

    /**
     * Determine whether the user can list the team's events.
     */
    public function viewAny(User $user, Team $team): bool
    {
        return $this->isMember($user, $team->id);
    }

    /**
     * Determine whether the user can view the event.
     */
    public function view(User $user, Event $event): bool
    {
        return $this->isMember($user, $event->team_id);
    }

    /**
     * Determine whether the user can send the event again, to any destination of its team.
     */
    public function replay(User $user, Event $event): bool
    {
        return $this->canManage($user, $event->team_id);
    }
}
