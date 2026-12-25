<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RouteEvent implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $eventId) {}

    /**
     * Route the event to its connections' destinations. Built in Phase 3.
     */
    public function handle(): void {}
}
