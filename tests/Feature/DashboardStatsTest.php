<?php

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Enums\TeamRole;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-20 15:00:00');
    $this->team = Team::factory()->create();
    $this->member = memberOf($this->team, TeamRole::Member);
});

function dashboard($test)
{
    return $test->actingAs($test->member)->get(route('dashboard', ['current_team' => $test->team]))->assertOk();
}

test('the dashboard shows today\'s events, success rate and failing destinations of the team only', function () {
    Event::factory()->count(3)->create(['team_id' => $this->team->id]);
    $yesterday = Event::factory()->create(['team_id' => $this->team->id, 'received_at' => now()->subDay()]);
    Event::factory()->count(5)->create();

    foreach ([DeliveryStatus::Succeeded, DeliveryStatus::Succeeded, DeliveryStatus::Succeeded, DeliveryStatus::Failed, DeliveryStatus::Pending] as $status) {
        Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $yesterday->id, 'status' => $status]);
    }
    Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $yesterday->id, 'status' => DeliveryStatus::Failed, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    Delivery::factory()->create(['status' => DeliveryStatus::Failed]);

    Destination::factory()->for($this->team)->create(['name' => 'Healthy API']);
    Destination::factory()->for($this->team)->create(['name' => 'Broken API'])->forceFill(['status' => DestinationStatus::CircuitOpen, 'consecutive_failures' => 20])->save();
    Destination::factory()->for($this->team)->create(['name' => 'Flaky API'])->forceFill(['consecutive_failures' => 2])->save();
    Destination::factory()->create(['name' => 'Other team API'])->forceFill(['consecutive_failures' => 9])->save();

    dashboard($this)
        ->assertSeeInOrder(['Events today', '3', 'Deliveries succeeded today', '75%', 'Failing destinations', '2'])
        ->assertSeeInOrder(['Broken API', 'circuit open', 'Flaky API', '2 failures'])
        ->assertDontSee('Healthy API')
        ->assertDontSee('Other team API');
});

test('the success rate is empty when no delivery finished today', function () {
    Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Pending]);

    dashboard($this)->assertSeeInOrder(['Deliveries succeeded today', '—']);
});

test('the stats are cached for 30 seconds', function () {
    config(['cache.default' => 'array']);
    Event::factory()->create(['team_id' => $this->team->id]);
    dashboard($this)->assertSeeInOrder(['Events today', '1', 'Deliveries']);

    Event::factory()->create(['team_id' => $this->team->id]);
    $this->travel(29)->seconds();
    dashboard($this)->assertSeeInOrder(['Events today', '1', 'Deliveries']);

    $this->travel(2)->seconds();
    dashboard($this)->assertSeeInOrder(['Events today', '2', 'Deliveries']);
});

test('the dashboard has the live tail', function () {
    dashboard($this)->assertSee('data-test="live-tail"', false);
});
