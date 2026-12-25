<?php

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
});

function sweep(): void
{
    test()->artisan('deliveries:sweep')->assertSuccessful();
}

it('runs every minute', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event) => str_contains((string) $event->command, 'deliveries:sweep'));

    expect($event?->expression)->toBe('* * * * *');
});

it('queues a retry whose job was lost', function () {
    $lost = Delivery::factory()->create(['status' => DeliveryStatus::RetryScheduled, 'next_attempt_at' => now()->subSeconds(121)]);
    $late = Delivery::factory()->create(['status' => DeliveryStatus::RetryScheduled, 'next_attempt_at' => now()->subSeconds(60)]);
    $future = Delivery::factory()->create(['status' => DeliveryStatus::RetryScheduled, 'next_attempt_at' => now()->addHour()]);

    sweep();

    Queue::assertPushed(DeliverWebhook::class, 1);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $lost->id && $job->delay === null);
    expect($lost->fresh()->next_attempt_at->equalTo(now()))->toBeTrue()
        ->and($late->fresh()->next_attempt_at->equalTo(now()->subSeconds(60)))->toBeTrue()
        ->and($future->fresh()->status)->toBe(DeliveryStatus::RetryScheduled);
});

it('queues a lost retry only once every two minutes', function () {
    Delivery::factory()->create(['status' => DeliveryStatus::RetryScheduled, 'next_attempt_at' => now()->subMinutes(5)]);

    sweep();
    $this->travel(1)->minute();
    sweep();

    Queue::assertPushed(DeliverWebhook::class, 1);

    $this->travel(2)->minutes();
    sweep();

    Queue::assertPushed(DeliverWebhook::class, 2);
});

it('queues a pending delivery whose job was lost', function () {
    $lost = Delivery::factory()->create(['created_at' => now()->subMinutes(3)]);
    Delivery::factory()->create(['created_at' => now()->subMinute()]);

    sweep();

    Queue::assertPushed(DeliverWebhook::class, 1);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $lost->id);
});

it('leaves deliveries waiting for a destination that is not active', function (DestinationStatus $status) {
    $delivery = Delivery::factory()->create(['created_at' => now()->subHour()]);
    $delivery->destination->update(['status' => $status]);

    sweep();

    Queue::assertNothingPushed();
})->with([DestinationStatus::Paused, DestinationStatus::CircuitOpen]);

it('finishes an attempt whose worker stopped and schedules a retry', function () {
    $stuck = Delivery::factory()->create(['status' => DeliveryStatus::InFlight, 'attempt_count' => 1, 'updated_at' => now()->subSeconds(10 + 301)]);
    $running = Delivery::factory()->create(['status' => DeliveryStatus::InFlight, 'updated_at' => now()->subSeconds(10 + 299)]);

    sweep();

    $stuck->refresh();
    $attempt = $stuck->attempts()->sole();

    expect($stuck->status)->toBe(DeliveryStatus::RetryScheduled)
        ->and($stuck->attempt_count)->toBe(2)
        ->and($stuck->last_error)->toBe('The worker stopped before the attempt finished.')
        ->and($attempt->attempt_number)->toBe(2)
        ->and($attempt->response_status)->toBeNull()
        ->and($running->fresh()->status)->toBe(DeliveryStatus::InFlight)
        ->and($running->attempts()->count())->toBe(0);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $stuck->id
        && $job->delay->equalTo($stuck->next_attempt_at));
});

it('waits longer for a destination with a longer timeout', function () {
    $delivery = Delivery::factory()->create(['status' => DeliveryStatus::InFlight, 'updated_at' => now()->subSeconds(320)]);
    $delivery->destination->update(['timeout_seconds' => 30]);

    sweep();

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::InFlight);
});

it('fails a stuck delivery that has used all its attempts', function () {
    $delivery = Delivery::factory()->create(['status' => DeliveryStatus::InFlight, 'attempt_count' => 6, 'updated_at' => now()->subHour()]);
    $delivery->destination->update(['max_attempts' => 7]);

    sweep();

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Failed);
    Queue::assertNotPushed(DeliverWebhook::class);
});
