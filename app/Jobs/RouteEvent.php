<?php

namespace App\Jobs;

use App\Actions\Events\RouteEventAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

class RouteEvent implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $eventId)
    {
        $this->onQueue('ingest-routing');
    }

    public function handle(RouteEventAction $routeEvent): void
    {
        Context::add('event_id', $this->eventId);

        $routeEvent->handle($this->eventId);
    }
}
