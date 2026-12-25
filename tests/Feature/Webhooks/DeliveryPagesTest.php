<?php

use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Jobs\ReplayDeliveriesChunk;
use App\Models\BulkReplay;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class, ReplayDeliveriesChunk::class]);
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->destination = Destination::factory()->for($this->team)->create(['name' => 'Billing API']);
    $this->delivery = Delivery::factory()->create([
        'team_id' => $this->team->id,
        'destination_id' => $this->destination->id,
        'status' => DeliveryStatus::Failed,
    ]);

    $this->otherTeam = Team::factory()->create();
    $this->otherDelivery = Delivery::factory()->create(['team_id' => $this->otherTeam->id]);
    $this->otherDelivery->destination->update(['name' => 'Other team API']);
});

function deliveriesPage(Team $team, $user)
{
    inTeam($team);

    return Livewire::actingAs($user)->test('pages::deliveries.index');
}

test('the delivery list shows only the team\'s deliveries', function () {
    $this->actingAs($this->owner)
        ->get(route('deliveries.index', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('Billing API')
        ->assertDontSee('Other team API');
});

test('someone outside the team cannot open the list', function () {
    $this->actingAs(memberOf($this->otherTeam, TeamRole::Owner))
        ->get(route('deliveries.index', ['current_team' => $this->team]))
        ->assertForbidden();
});

test('the list can be filtered', function () {
    Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Succeeded]);

    deliveriesPage($this->team, $this->owner)
        ->set('status', 'failed')
        ->assertSeeHtml('Billing API')
        ->assertSet('status', 'failed')
        ->tap(fn ($page) => expect($page->instance()->deliveries->total())->toBe(1))
        ->set('status', 'not-a-status')
        ->tap(fn ($page) => expect($page->instance()->deliveries->total())->toBe(2))
        ->set('from', 'garbage')
        ->assertOk();
});

test('an owner can replay a delivery', function () {
    deliveriesPage($this->team, $this->owner)->call('replay', $this->delivery->id)->assertOk();

    expect($this->delivery->replays()->sole())
        ->replayed_by_user_id->toBe($this->owner->id)
        ->status->toBe(DeliveryStatus::Pending)
        ->and($this->delivery->fresh()->status)->toBe(DeliveryStatus::Failed);
});

test('a delivery whose payload has expired cannot be replayed, to its destination or another', function () {
    emptyMongoPayloads();
    moveToMongo($this->delivery->event);
    emptyMongoPayloads();
    $other = Destination::factory()->for($this->team)->create();

    deliveriesPage($this->team, $this->owner)
        ->call('replay', $this->delivery->id)
        ->assertOk()
        ->assertDispatched('toast-show', fn (string $name, array $params) => $params['dataset']['variant'] === 'danger'
            && $params['slots']['text'] === "This event's payload has expired, so it cannot be sent again.");

    Livewire::flushState();
    deliveriesPage($this->team, $this->owner)
        ->call('chooseReplayDestination', $this->delivery->id)
        ->set('replayDestinationId', $other->id)
        ->call('replayTo')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect(Delivery::query()->where('is_replay', true)->count())->toBe(0);
});

test('a member can see deliveries but not replay or cancel them', function () {
    $member = memberOf($this->team, TeamRole::Member);
    $waiting = Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Pending]);

    deliveriesPage($this->team, $member)
        ->assertSee('Billing API')
        ->assertDontSeeHtml('data-test="replay-button"')
        ->call('replay', $this->delivery->id)
        ->assertForbidden();

    Livewire::flushState();
    deliveriesPage($this->team, $member)->call('confirmBulkReplay')->assertForbidden();

    Livewire::flushState();
    deliveriesPage($this->team, $member)->set('selected', [$waiting->id])->call('cancelSelected')->assertForbidden();

    expect($this->delivery->replays()->count())->toBe(0)
        ->and($this->delivery->fresh()->status)->toBe(DeliveryStatus::Failed)
        ->and($waiting->fresh()->status)->toBe(DeliveryStatus::Pending)
        ->and(BulkReplay::count())->toBe(0);
});

test('a user from team B cannot replay team A\'s delivery', function () {
    $outsider = memberOf($this->otherTeam, TeamRole::Owner);

    $this->actingAs($outsider)
        ->get(route('deliveries.index', ['current_team' => $this->team]))
        ->assertForbidden();

    deliveriesPage($this->otherTeam, $outsider)
        ->call('replay', $this->delivery->id)
        ->assertNotFound();

    expect($this->delivery->replays()->count())->toBe(0);
});

test('an owner can replay an event to another destination of the team', function () {
    $other = Destination::factory()->for($this->team)->create();

    deliveriesPage($this->team, $this->owner)
        ->call('chooseReplayDestination', $this->delivery->id)
        ->set('replayDestinationId', $other->id)
        ->call('replayTo')
        ->assertHasNoErrors();

    expect(Delivery::query()->where('destination_id', $other->id)->sole())
        ->event_id->toBe($this->delivery->event_id)
        ->is_replay->toBeTrue();
});

test('an event cannot be replayed to another team\'s destination', function () {
    deliveriesPage($this->team, $this->owner)
        ->call('chooseReplayDestination', $this->delivery->id)
        ->set('replayDestinationId', $this->otherDelivery->destination_id)
        ->call('replayTo')
        ->assertHasErrors(['replayDestinationId' => 'exists']);

    expect(Delivery::query()->where('is_replay', true)->count())->toBe(0);
});

test('an owner can cancel selected waiting deliveries', function () {
    $waiting = Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::RetryScheduled]);

    deliveriesPage($this->team, $this->owner)
        ->set('selected', [$waiting->id, $this->delivery->id, $this->otherDelivery->id])
        ->call('cancelSelected')
        ->assertSet('selected', []);

    expect($waiting->fresh()->status)->toBe(DeliveryStatus::Cancelled)
        ->and($this->delivery->fresh()->status)->toBe(DeliveryStatus::Failed)
        ->and($this->otherDelivery->fresh()->status)->toBe(DeliveryStatus::Pending);
});

test('a bulk replay shows the number of deliveries before it starts', function () {
    Delivery::factory()->count(2)->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Failed]);

    $page = deliveriesPage($this->team, $this->owner)
        ->set('status', 'failed')
        ->call('confirmBulkReplay')
        ->assertSet('bulkCount', 3)
        ->assertSee('3 deliveries will be sent again.');

    expect(BulkReplay::count())->toBe(0);

    $page->call('startBulkReplay')->assertSeeHtml('data-test="bulk-replay-progress"');

    expect(BulkReplay::sole())
        ->total->toBe(3)
        ->filters->toBe(['status' => 'failed']);
});

test('a second bulk replay is rejected while one is running', function () {
    deliveriesPage($this->team, $this->owner)
        ->call('startBulkReplay')
        ->call('startBulkReplay');

    expect(BulkReplay::count())->toBe(1);
});

test('an owner can cancel the running bulk replay', function () {
    deliveriesPage($this->team, $this->owner)
        ->call('startBulkReplay')
        ->call('cancelBulkReplay')
        ->assertDontSeeHtml('data-test="bulk-replay-progress"');

    expect(BulkReplay::sole()->cancelled_at)->not->toBeNull();
});
