<?php

use App\Actions\Deliveries\CancelDeliveries;
use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Events\DeliveryStatusChanged;
use App\Events\EventReceived;
use App\Jobs\DeliverWebhook;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Event;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('an ingested event and its delivery status changes are broadcast to the team', function () {
    Events::fake([EventReceived::class, DeliveryStatusChanged::class]);
    Http::preventStrayRequests();
    Http::fake(['receiver.test/*' => Http::response('ok')]);
    $connection = Connection::factory()->create();
    $connection->destination->update(['url' => 'https://receiver.test/hooks']);
    $teamId = $connection->team_id;

    $this->call('POST', $connection->source->ingestUrl(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"type":"invoice.paid"}')
        ->assertAccepted();

    $event = Event::sole();
    $delivery = Delivery::sole();
    Events::assertDispatched(EventReceived::class, fn (EventReceived $broadcast) => $broadcast->teamId === $teamId && $broadcast->eventId === $event->id);
    Events::assertDispatched(DeliveryStatusChanged::class, fn (DeliveryStatusChanged $broadcast) => $broadcast->deliveryId === $delivery->id && $broadcast->status === DeliveryStatus::InFlight);
    Events::assertDispatched(DeliveryStatusChanged::class, fn (DeliveryStatusChanged $broadcast) => $broadcast->deliveryId === $delivery->id && $broadcast->status === DeliveryStatus::Succeeded);
});

test('a failed attempt and a cancellation are broadcast', function () {
    Events::fake([DeliveryStatusChanged::class]);
    Queue::fake([DeliverWebhook::class]);
    Http::preventStrayRequests();
    Http::fake(['receiver.test/*' => Http::response('down', 503)]);
    $delivery = Delivery::factory()->create();
    $delivery->destination->update(['url' => 'https://receiver.test/hooks']);

    deliverNow($delivery->id);
    app(CancelDeliveries::class)->handle($delivery->team, memberOf($delivery->team, TeamRole::Owner), [$delivery->id]);

    Events::assertDispatched(DeliveryStatusChanged::class, fn (DeliveryStatusChanged $broadcast) => $broadcast->status === DeliveryStatus::RetryScheduled);
    Events::assertDispatched(DeliveryStatusChanged::class, fn (DeliveryStatusChanged $broadcast) => $broadcast->status === DeliveryStatus::Cancelled && $broadcast->teamId === $delivery->team_id);
});

test('broadcasts go to the team\'s private channel and carry only ids and the status', function () {
    $eventReceived = new EventReceived(7, '01jevent');
    $statusChanged = new DeliveryStatusChanged(7, '01jdelivery', DeliveryStatus::Failed);

    expect($eventReceived->broadcastOn()[0]->name)->toBe('private-team.7')
        ->and($eventReceived->broadcastWith())->toBe(['id' => '01jevent'])
        ->and($statusChanged->broadcastOn()[0]->name)->toBe('private-team.7')
        ->and($statusChanged->broadcastWith())->toBe(['id' => '01jdelivery', 'status' => 'failed']);
});

test('the live tail lists the team\'s newest events with their deliveries, and no other team\'s', function () {
    $team = Team::factory()->create();
    $member = memberOf($team, TeamRole::Member);
    $delivery = Delivery::factory()->create(['team_id' => $team->id, 'status' => DeliveryStatus::Failed]);
    $delivery->destination->update(['name' => 'Billing API']);
    $otherEvent = Event::factory()->create();
    $otherEvent->source->update(['name' => 'Other team source']);

    inTeam($team);

    Livewire::actingAs($member)->test('live-tail')
        ->assertSet('teamId', $team->id)
        ->assertSee('Billing API: failed')
        ->assertSee($delivery->event->source->name)
        ->assertDontSee('Other team source')
        ->assertSeeHtml("channel: 'team.{$team->id}'");
});
