<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * Live updates of a team: new events and delivery status changes. Only members may listen.
 */
Broadcast::channel('team.{teamId}', function (User $user, int $teamId) {
    return $user->teamMemberships()->where('team_id', $teamId)->exists();
});
