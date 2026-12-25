<?php

namespace App\Jobs;

use App\Actions\Events\RouteEventAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RouteEvent implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $eventId) {}

    public function handle(RouteEventAction $routeEvent): void
    {
        $routeEvent->handle($this->eventId);
    }
}
