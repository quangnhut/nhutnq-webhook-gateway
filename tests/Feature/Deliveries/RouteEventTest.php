<?php

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\RouteEvent;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => Queue::fake([DeliverWebhook::class]));

/**
 * @param  array<string, mixed>  $attributes
 */
function connectionFrom(Source $source, array $attributes = []): Connection
{
    return Connection::factory()->create(['team_id' => $source->team_id, 'source_id' => $source->id, ...$attributes]);
}

function invoicePaidEvent(Source $source): Event
{
    return Event::factory()->create([
        'team_id' => $source->team_id,
        'source_id' => $source->id,
        'body' => '{"type": "invoice.paid"}',
        'headers' => ['x-env' => ['prod']],
    ]);
}

it('creates a pending delivery for each matching connection and sends each one', function () {
    $source = Source::factory()->create();
    $first = connectionFrom($source);
    $second = connectionFrom($source, ['filter' => ['all' => [
        ['path' => 'body.type', 'op' => 'eq', 'value' => 'invoice.paid'],
        ['path' => 'headers.x-env', 'op' => 'in', 'value' => ['prod']],
    ]]]);
    $event = invoicePaidEvent($source);

    RouteEvent::dispatchSync($event->id);

    $deliveries = Delivery::all();

    expect($deliveries)->toHaveCount(2)
        ->and($deliveries->pluck('destination_id')->sort()->values()->all())
        ->toBe(collect([$first->destination_id, $second->destination_id])->sort()->values()->all())
        ->and($deliveries->every(fn (Delivery $delivery) => $delivery->event_id === $event->id
            && $delivery->team_id === $source->team_id
            && $delivery->status === DeliveryStatus::Pending))->toBeTrue();

    Queue::assertPushed(DeliverWebhook::class, 2);
    foreach ($deliveries as $delivery) {
        Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $delivery->id);
    }
});

it('creates no delivery when the filter does not match', function () {
    $source = Source::factory()->create();
    connectionFrom($source, ['filter' => ['all' => [['path' => 'body.type', 'op' => 'eq', 'value' => 'charge.failed']]]]);

    RouteEvent::dispatchSync(invoicePaidEvent($source)->id);

    expect(Delivery::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('skips inactive connections and connections of other sources', function () {
    $source = Source::factory()->create();
    connectionFrom($source, ['is_active' => false]);
    connectionFrom(Source::factory()->create(['team_id' => $source->team_id]));

    RouteEvent::dispatchSync(invoicePaidEvent($source)->id);

    expect(Delivery::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('never routes to a connection of another team', function () {
    $source = Source::factory()->create();
    $otherTeam = Team::factory()->create();
    Connection::factory()->create([
        'team_id' => $otherTeam->id,
        'source_id' => $source->id,
        'destination_id' => Destination::factory()->create(['team_id' => $otherTeam->id])->id,
    ]);

    RouteEvent::dispatchSync(invoicePaidEvent($source)->id);

    expect(Delivery::count())->toBe(0);
});

it('does not deliver an event twice when it is routed twice', function () {
    $source = Source::factory()->create();
    connectionFrom($source);
    connectionFrom($source);
    $event = invoicePaidEvent($source);

    RouteEvent::dispatchSync($event->id);
    RouteEvent::dispatchSync($event->id);

    expect(Delivery::count())->toBe(2);
    Queue::assertPushed(DeliverWebhook::class, 2);
});

it('keeps the delivery pending without sending it while the destination is not active', function (DestinationStatus $status) {
    $source = Source::factory()->create();
    $connection = connectionFrom($source);
    $connection->destination->update(['status' => $status]);

    RouteEvent::dispatchSync(invoicePaidEvent($source)->id);

    expect(Delivery::sole()->status)->toBe(DeliveryStatus::Pending);
    Queue::assertNothingPushed();
})->with([DestinationStatus::Paused, DestinationStatus::CircuitOpen]);

it('does nothing for an event that no longer exists', function () {
    RouteEvent::dispatchSync('01JUNKNOWNEVENTID000000000');

    expect(Delivery::count())->toBe(0);
});
