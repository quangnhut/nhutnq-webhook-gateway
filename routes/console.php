<?php

use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

Schedule::command('deliveries:sweep')->everyMinute()->withoutOverlapping();

Schedule::command('destinations:probe')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('retention:prune')->daily()->withoutOverlapping();
