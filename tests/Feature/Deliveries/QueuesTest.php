<?php

use App\Jobs\DeliverWebhook;
use App\Jobs\ReleaseWaitingDeliveries;
use App\Jobs\RouteEvent;
use App\Models\Connection;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('routes events on the ingest-routing queue and delivers on the deliveries queue', function () {
    Queue::fake();
    $connection = Connection::factory()->create();

    $this->call('POST', $connection->source->ingestUrl(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertAccepted();
    Queue::assertPushedOn('ingest-routing', RouteEvent::class);

    app()->call([new RouteEvent(Queue::pushed(RouteEvent::class)->first()->eventId), 'handle']);
    Queue::assertPushedOn('deliveries', DeliverWebhook::class);
});

it('schedules retries and releases waiting deliveries on the deliveries queue', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('', 500)]);

    deliverNow(Delivery::factory()->create()->id);
    ReleaseWaitingDeliveries::dispatch('any');

    Queue::assertPushedOn('deliveries', DeliverWebhook::class);
    Queue::assertPushedOn('deliveries', ReleaseWaitingDeliveries::class);
});

it('has Horizon work every queue, with replays after deliveries', function () {
    $supervisors = config('horizon.defaults');

    expect($supervisors['routing']['queue'])->toBe(['ingest-routing', 'default'])
        ->and($supervisors['delivery']['queue'])->toBe(['deliveries', 'replays'])
        ->and($supervisors['delivery']['balance'])->toBeFalse();
});
