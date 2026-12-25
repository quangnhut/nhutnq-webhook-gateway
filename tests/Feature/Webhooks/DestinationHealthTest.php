<?php

use App\Actions\Destinations\DestinationStats;
use App\Enums\DestinationStatus;
use App\Enums\TeamRole;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->member = memberOf($this->team, TeamRole::Member);
    $this->destination = Destination::factory()->for($this->team)->create();
    $this->delivery = Delivery::factory()->create(['team_id' => $this->team->id, 'destination_id' => $this->destination->id]);
});

/**
 * Record attempts of the test delivery with the given statuses and durations, made the given time ago.
 *
 * @param  list<array{0: int|null, 1: int}>  $attempts
 */
function recordAttempts(Delivery $delivery, array $attempts, CarbonInterface $at): void
{
    foreach ($attempts as [$status, $durationMs]) {
        DeliveryAttempt::factory()->for($delivery)->create([
            'response_status' => $status,
            'duration_ms' => $durationMs,
            'error' => $status === null ? 'Connection refused' : null,
            'attempted_at' => $at,
        ]);
    }
}

test('the success rate and p95 latency cover only attempts in the period', function () {
    recordAttempts($this->delivery, [[200, 100], [200, 200], [201, 300], [500, 400]], now()->subHours(2));
    recordAttempts($this->delivery, [[503, 5000], [null, 9000]], now()->subDays(3));
    recordAttempts($this->delivery, [[200, 1]], now()->subDays(8));

    $stats = app(DestinationStats::class);

    expect($stats->since($this->destination, now()->subDay()))->toBe(['attempts' => 4, 'success_rate' => 75.0, 'p95_ms' => 385])
        ->and($stats->since($this->destination, now()->subDays(7)))->toBe(['attempts' => 6, 'success_rate' => 50.0, 'p95_ms' => 8000]);
});

test('a destination without attempts has no rate or latency', function () {
    expect(app(DestinationStats::class)->since($this->destination, now()->subDay()))
        ->toBe(['attempts' => 0, 'success_rate' => null, 'p95_ms' => null]);
});

test('the stats leave out other destinations\' attempts', function () {
    recordAttempts($this->delivery, [[200, 100]], now());
    recordAttempts(Delivery::factory()->create(['team_id' => $this->team->id]), [[500, 100]], now());

    expect(app(DestinationStats::class)->since($this->destination, now()->subDay())['success_rate'])->toBe(100.0);
});

test('the destination page shows health, circuit status and recent failures', function () {
    $this->destination->forceFill(['status' => DestinationStatus::CircuitOpen, 'consecutive_failures' => 20, 'circuit_opened_at' => now()->subMinutes(5)])->save();
    recordAttempts($this->delivery, [[200, 120], [502, 80]], now()->subMinute());
    recordAttempts($this->delivery, [[null, 0]], now());
    DeliveryAttempt::factory()->for(Delivery::factory()->create(['team_id' => $this->team->id]))->create(['response_status' => null, 'error' => 'Another destination failed']);

    $this->actingAs($this->member)
        ->get(route('destinations.show', ['current_team' => $this->team, 'destination' => $this->destination]))
        ->assertOk()
        ->assertSee('Circuit open')
        ->assertSee('20 failures in a row')
        ->assertSeeInOrder(['Last 24 hours', '33.3%', 'Last 7 days', '33.3%'])
        ->assertSeeInOrder(['Recent failures', 'Connection refused', '502'])
        ->assertDontSee('Another destination failed')
        ->assertSee(route('events.show', ['current_team' => $this->team, 'event' => $this->delivery->event_id]));
});
