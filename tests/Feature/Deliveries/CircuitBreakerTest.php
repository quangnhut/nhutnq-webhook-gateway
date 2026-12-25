<?php

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\ReleaseWaitingDeliveries;
use App\Models\Delivery;
use App\Models\Destination;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake([DeliverWebhook::class, ReleaseWaitingDeliveries::class]);
    config(['gateway.circuit_breaker_threshold' => 3]);
    $this->freezeSecond();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function deliveryTo(Destination $destination, array $attributes = []): Delivery
{
    return Delivery::factory()->create(['team_id' => $destination->team_id, 'destination_id' => $destination->id, ...$attributes]);
}

function failTimes(Destination $destination, int $times): void
{
    Http::fake(['*' => Http::response('', 500)]);

    for ($i = 0; $i < $times; $i++) {
        deliverNow(deliveryTo($destination)->id);
    }
}

function openCircuit(?CarbonInterface $openedAt = null): Destination
{
    $destination = Destination::factory()->create(['status' => DestinationStatus::CircuitOpen]);
    $destination->forceFill(['consecutive_failures' => 3, 'circuit_opened_at' => $openedAt ?? now()->subMinutes(5)])->save();

    return $destination;
}

it('opens the circuit after the threshold of consecutive failures', function () {
    $destination = Destination::factory()->create();

    failTimes($destination, 2);
    expect($destination->fresh()->status)->toBe(DestinationStatus::Active);

    failTimes($destination, 1);
    $destination->refresh();

    expect($destination->status)->toBe(DestinationStatus::CircuitOpen)
        ->and($destination->consecutive_failures)->toBe(3)
        ->and($destination->circuit_opened_at->equalTo(now()))->toBeTrue();
});

it('counts failures that are not retried', function () {
    $destination = Destination::factory()->create();
    Http::fake(['*' => Http::response('', 404)]);

    foreach (range(1, 3) as $ignored) {
        deliverNow(deliveryTo($destination)->id);
    }

    expect($destination->fresh()->status)->toBe(DestinationStatus::CircuitOpen);
});

it('starts counting again after a success', function () {
    $destination = Destination::factory()->create();
    Http::fakeSequence()->push('', 500)->push('', 500)->push('ok')->push('', 500)->push('', 500);

    foreach (range(1, 5) as $ignored) {
        deliverNow(deliveryTo($destination)->id);
    }

    expect($destination->fresh())
        ->status->toBe(DestinationStatus::Active)
        ->consecutive_failures->toBe(2);
});

it('keeps the time the circuit opened when more failures come in', function () {
    $destination = Destination::factory()->create();
    failTimes($destination, 3);
    $openedAt = $destination->fresh()->circuit_opened_at;

    $this->travel(5)->minutes();
    app()->call([new DeliverWebhook(deliveryTo($destination)->id, probe: true), 'handle']);

    expect($destination->fresh())
        ->consecutive_failures->toBe(4)
        ->circuit_opened_at->equalTo($openedAt)->toBeTrue();
});

it('holds deliveries as pending while the circuit is open', function () {
    $destination = openCircuit();
    $retry = deliveryTo($destination, ['status' => DeliveryStatus::RetryScheduled, 'attempt_count' => 2, 'next_attempt_at' => now()]);
    Http::fake();

    deliverNow($retry->id);

    Http::assertNothingSent();
    expect($retry->fresh())
        ->status->toBe(DeliveryStatus::Pending)
        ->attempt_count->toBe(2)
        ->next_attempt_at->toBeNull();
});

it('probes every five minutes', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event) => str_contains((string) $event->command, 'destinations:probe'));

    expect($event?->expression)->toBe('*/5 * * * *');
});

it('probes an open circuit with its oldest waiting delivery', function () {
    $destination = openCircuit();
    deliveryTo($destination, ['created_at' => now()->subMinute()]);
    $oldest = deliveryTo($destination, ['created_at' => now()->subMinutes(2)]);
    $recent = openCircuit(now()->subMinutes(4));
    deliveryTo($recent);

    $this->artisan('destinations:probe')->assertSuccessful();

    Queue::assertPushed(DeliverWebhook::class, 1);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $oldest->id && $job->probe);
});

it('keeps the circuit open when the probe fails', function () {
    $destination = openCircuit();
    $delivery = deliveryTo($destination);
    Http::fake(['*' => Http::response('', 500)]);

    app()->call([new DeliverWebhook($delivery->id, probe: true), 'handle']);

    Http::assertSentCount(1);
    expect($destination->fresh()->status)->toBe(DestinationStatus::CircuitOpen)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::RetryScheduled);
    Queue::assertNotPushed(ReleaseWaitingDeliveries::class);
});

it('closes the circuit when the probe succeeds and releases the waiting deliveries', function () {
    $destination = openCircuit();
    $probe = deliveryTo($destination);
    Http::fake();

    app()->call([new DeliverWebhook($probe->id, probe: true), 'handle']);

    expect($destination->fresh())
        ->status->toBe(DestinationStatus::Active)
        ->consecutive_failures->toBe(0)
        ->circuit_opened_at->toBeNull()
        ->and($probe->fresh()->status)->toBe(DeliveryStatus::Succeeded);
    Queue::assertPushed(ReleaseWaitingDeliveries::class, fn (ReleaseWaitingDeliveries $job) => $job->destinationId === $destination->id);
});

it('releases waiting deliveries a few per second, oldest first', function () {
    config(['gateway.circuit_release_per_second' => 2]);
    $destination = Destination::factory()->create();
    $waiting = collect(range(5, 1))->map(fn (int $minutes) => deliveryTo($destination, ['created_at' => now()->subMinutes($minutes)]));
    $finished = deliveryTo($destination, ['status' => DeliveryStatus::Failed]);

    app()->call([new ReleaseWaitingDeliveries($destination->id), 'handle']);

    $delays = $waiting->map(fn (Delivery $delivery) => (int) now()->diffInSeconds($delivery->fresh()->next_attempt_at))->all();

    expect($delays)->toBe([0, 0, 1, 1, 2]);
    Queue::assertPushed(DeliverWebhook::class, 5);
    Queue::assertNotPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $finished->id);
    foreach ($waiting as $delivery) {
        Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $delivery->id
            && $job->delay->equalTo($delivery->fresh()->next_attempt_at));
    }
});

it('releases at the destination rate limit when it has one', function () {
    $destination = Destination::factory()->create(['rate_limit_per_second' => 1]);
    $waiting = collect(range(3, 1))->map(fn (int $minutes) => deliveryTo($destination, ['created_at' => now()->subMinutes($minutes)]));

    app()->call([new ReleaseWaitingDeliveries($destination->id), 'handle']);

    expect($waiting->map(fn (Delivery $delivery) => (int) now()->diffInSeconds($delivery->fresh()->next_attempt_at))->all())
        ->toBe([0, 1, 2]);
});
