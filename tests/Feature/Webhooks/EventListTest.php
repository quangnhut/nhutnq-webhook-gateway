<?php

use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Models\Delivery;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->member = memberOf($this->team, TeamRole::Member);
    $this->stripe = Source::factory()->for($this->team)->create(['name' => 'Stripe']);
    $this->github = Source::factory()->for($this->team)->create(['name' => 'GitHub']);

    $this->otherTeam = Team::factory()->create();
    $this->otherEvent = Event::factory()->create(['team_id' => $this->otherTeam->id, 'idempotency_key' => 'shared-key']);
});

/**
 * The ids of the events the list shows for the given filters, in order.
 *
 * @param  array<string, string>  $filters
 * @return list<string>
 */
function listedEventIds(Team $team, $user, array $filters = []): array
{
    inTeam($team);

    $page = Livewire::actingAs($user)->test('pages::events.index');

    foreach ($filters as $name => $value) {
        $page->set($name, $value);
    }

    return $page->instance()->events->getCollection()->pluck('id')->all();
}

test('the list shows the team\'s events, newest first, and never another team\'s', function () {
    $older = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'received_at' => now()->subHour()]);
    $newer = Event::factory()->for($this->github)->create(['team_id' => $this->team->id]);

    expect(listedEventIds($this->team, $this->member))->toBe([$newer->id, $older->id]);

    $this->actingAs($this->member)
        ->get(route('events.index', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee($newer->id)
        ->assertDontSee($this->otherEvent->id);
});

test('someone outside the team cannot open the list', function () {
    $this->actingAs(memberOf($this->otherTeam, TeamRole::Owner))
        ->get(route('events.index', ['current_team' => $this->team]))
        ->assertForbidden();
});

test('the list can be filtered by source', function () {
    $fromStripe = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id]);
    Event::factory()->for($this->github)->create(['team_id' => $this->team->id]);

    expect(listedEventIds($this->team, $this->member, ['source_id' => $this->stripe->id]))->toBe([$fromStripe->id])
        ->and(listedEventIds($this->team, $this->member, ['source_id' => $this->otherEvent->source_id]))->toBe([]);
});

test('the list can be filtered by delivery status, or by having no deliveries', function () {
    $failed = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id]);
    Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $failed->id, 'status' => DeliveryStatus::Failed]);
    Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $failed->id, 'status' => DeliveryStatus::Succeeded]);
    $succeeded = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'received_at' => now()->subMinute()]);
    Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $succeeded->id, 'status' => DeliveryStatus::Succeeded]);
    $unrouted = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'received_at' => now()->subMinutes(2)]);

    expect(listedEventIds($this->team, $this->member, ['status' => 'failed']))->toBe([$failed->id])
        ->and(listedEventIds($this->team, $this->member, ['status' => 'succeeded']))->toBe([$failed->id, $succeeded->id])
        ->and(listedEventIds($this->team, $this->member, ['status' => 'none']))->toBe([$unrouted->id])
        ->and(listedEventIds($this->team, $this->member, ['status' => 'not-a-status']))->toHaveCount(3);
});

test('the list can be filtered by date range', function () {
    $this->travelTo('2026-12-20 12:00:00');
    $inside = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'received_at' => '2026-12-18 23:59:00']);
    Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'received_at' => '2026-12-19 00:00:00']);
    Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'received_at' => '2026-12-16 23:59:59']);

    expect(listedEventIds($this->team, $this->member, ['from' => '2026-12-17', 'to' => '2026-12-18']))->toBe([$inside->id])
        ->and(listedEventIds($this->team, $this->member, ['from' => 'garbage']))->toHaveCount(3);
});

test('the search finds an event by id or by idempotency key, only in the team', function () {
    $event = Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'idempotency_key' => 'evt_123']);
    Event::factory()->for($this->stripe)->create(['team_id' => $this->team->id, 'idempotency_key' => 'evt_1234']);
    $shared = Event::factory()->for($this->github)->create(['team_id' => $this->team->id, 'idempotency_key' => 'shared-key']);

    expect(listedEventIds($this->team, $this->member, ['search' => strtoupper($event->id)]))->toBe([$event->id])
        ->and(listedEventIds($this->team, $this->member, ['search' => ' evt_123 ']))->toBe([$event->id])
        ->and(listedEventIds($this->team, $this->member, ['search' => 'shared-key']))->toBe([$shared->id])
        ->and(listedEventIds($this->team, $this->member, ['search' => $this->otherEvent->id]))->toBe([]);
});

test('the list is paginated with a cursor', function () {
    Event::factory()->count(26)->for($this->stripe)->sequence(fn ($sequence) => [
        'team_id' => $this->team->id,
        'received_at' => now()->subSeconds($sequence->index),
    ])->create();

    inTeam($this->team);
    $page = Livewire::actingAs($this->member)->test('pages::events.index');
    $firstPage = $page->instance()->events;

    expect($firstPage->getCollection())->toHaveCount(25)
        ->and($firstPage->hasMorePages())->toBeTrue();

    $page->call('setPage', $firstPage->nextCursor()->encode(), 'cursor');

    expect($page->instance()->events->getCollection())->toHaveCount(1);
});
