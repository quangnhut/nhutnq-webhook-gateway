<?php

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Event;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Make the records created so far older than the retention period.
 */
function passRetentionPeriod(): void
{
    test()->travel(config('gateway.retention_days') + 1)->days();
}

function pruneOldRecords(): void
{
    test()->artisan('retention:prune')->assertSuccessful();
}

it('runs daily', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event) => str_contains((string) $event->command, 'retention:prune'));

    expect($event?->expression)->toBe('0 0 * * *');
});

it('deletes finished deliveries older than the retention period, with their attempts', function (DeliveryStatus $status) {
    $old = Delivery::factory()->create(['status' => $status]);
    DeliveryAttempt::factory()->for($old)->create();
    passRetentionPeriod();
    $recent = Delivery::factory()->create(['status' => $status]);

    $this->artisan('retention:prune')
        ->expectsOutput('Deleted 1 attempts, 1 deliveries and 1 events.')
        ->assertSuccessful();

    expect(Delivery::pluck('id')->all())->toBe([$recent->id])
        ->and(DeliveryAttempt::count())->toBe(0)
        ->and(Event::pluck('id')->all())->toBe([$recent->event_id]);
})->with([DeliveryStatus::Succeeded, DeliveryStatus::Failed, DeliveryStatus::Cancelled]);

it('keeps deliveries that are still waiting to be sent, and their events, but deletes their old attempts', function (DeliveryStatus $status) {
    $waiting = Delivery::factory()->create(['status' => $status]);
    DeliveryAttempt::factory()->for($waiting)->create();
    passRetentionPeriod();
    $recentAttempt = DeliveryAttempt::factory()->for($waiting)->create(['attempt_number' => 2]);

    pruneOldRecords();

    expect($waiting->fresh())->not->toBeNull()
        ->and($waiting->event->fresh())->not->toBeNull()
        ->and(DeliveryAttempt::pluck('id')->all())->toBe([$recentAttempt->id]);
})->with([DeliveryStatus::Pending, DeliveryStatus::InFlight, DeliveryStatus::RetryScheduled]);

it('deletes old events without deliveries and keeps recent ones', function () {
    $old = Event::factory()->create();
    passRetentionPeriod();
    $recent = Event::factory()->create();

    pruneOldRecords();

    expect(Event::pluck('id')->all())->toBe([$recent->id])
        ->and(Event::find($old->id))->toBeNull();
});

it('keeps a recent replay of a deleted delivery', function () {
    $original = Delivery::factory()->create(['status' => DeliveryStatus::Failed]);
    passRetentionPeriod();
    $replay = Delivery::factory()->create([
        'team_id' => $original->team_id,
        'event_id' => $original->event_id,
        'destination_id' => $original->destination_id,
        'status' => DeliveryStatus::Succeeded,
        'replay_of_id' => $original->id,
        'is_replay' => true,
    ]);

    pruneOldRecords();

    expect(Delivery::find($original->id))->toBeNull()
        ->and($replay->fresh()->replay_of_id)->toBeNull()
        ->and(Event::find($original->event_id))->not->toBeNull();
});

it('prunes every team', function () {
    $deliveries = Delivery::factory()->count(2)->create(['status' => DeliveryStatus::Succeeded]);
    passRetentionPeriod();

    pruneOldRecords();

    expect($deliveries->pluck('team_id')->unique())->toHaveCount(2)
        ->and(Delivery::count())->toBe(0)
        ->and(Event::count())->toBe(0);
});

it('deletes more rows than fit in one chunk', function () {
    $delivery = Delivery::factory()->create();
    DB::table('delivery_attempts')->insert(array_map(fn (int $number) => [
        'delivery_id' => $delivery->id,
        'attempt_number' => $number,
        'request_headers' => '{}',
        'attempted_at' => now(),
    ], range(1, 2001)));
    passRetentionPeriod();

    pruneOldRecords();

    expect(DeliveryAttempt::count())->toBe(0);
});
