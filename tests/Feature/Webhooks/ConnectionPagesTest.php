<?php

use App\Enums\TeamRole;
use App\Models\Connection;
use App\Models\Destination;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->source = Source::factory()->for($this->team)->create(['name' => 'Stripe']);
    $this->destination = Destination::factory()->for($this->team)->create(['name' => 'Billing']);

    $this->otherTeam = Team::factory()->create();
    $this->otherConnection = Connection::factory()->for($this->otherTeam)->create();
});

test('the connection list shows only the team\'s connections', function () {
    Connection::factory()->for($this->team)->create(['source_id' => $this->source, 'destination_id' => $this->destination]);
    $otherSourceName = $this->otherConnection->source->name;
    $otherDestinationName = $this->otherConnection->destination->name;

    $this->actingAs($this->owner)
        ->get(route('connections.index', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('Stripe')
        ->assertDontSee($otherSourceName)
        ->assertDontSee($otherDestinationName);
});

test('an owner can connect a source to a destination once', function () {
    inTeam($this->team);

    $page = Livewire::actingAs($this->owner)->test('pages::connections.index')
        ->set('source_id', $this->source->id)
        ->set('destination_id', $this->destination->id)
        ->call('create')
        ->assertHasNoErrors();

    expect(Connection::sole())
        ->team_id->toBe($this->team->id)
        ->source_id->toBe($this->source->id)
        ->destination_id->toBe($this->destination->id);

    $page->set('source_id', $this->source->id)
        ->set('destination_id', $this->destination->id)
        ->call('create')
        ->assertHasErrors(['destination_id' => 'unique']);
});

test('another team\'s source or destination cannot be connected', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::connections.index')
        ->set('source_id', $this->otherConnection->source_id)
        ->set('destination_id', $this->otherConnection->destination_id)
        ->call('create')
        ->assertHasErrors(['source_id' => 'exists', 'destination_id' => 'exists']);

    expect(Connection::count())->toBe(0);
});

test('a member cannot create, change or delete connections', function () {
    $connection = Connection::factory()->for($this->team)->create(['source_id' => $this->source, 'destination_id' => $this->destination]);
    $member = memberOf($this->team, TeamRole::Member);
    inTeam($this->team);

    Livewire::actingAs($member)->test('pages::connections.index')
        ->set('source_id', $this->source->id)
        ->set('destination_id', Destination::factory()->for($this->team)->create()->id)
        ->call('create')
        ->assertForbidden();
    Livewire::actingAs($member)->test('pages::connections.index')->call('toggle', $connection->id)->assertForbidden();
    Livewire::actingAs($member)->test('pages::connections.index')->call('delete', $connection->id)->assertForbidden();

    expect(Connection::count())->toBe(1)
        ->and($connection->fresh()->is_active)->toBeTrue();
});

test('an owner can deactivate and delete a connection', function () {
    $connection = Connection::factory()->for($this->team)->create(['source_id' => $this->source, 'destination_id' => $this->destination]);
    inTeam($this->team);

    $page = Livewire::actingAs($this->owner)->test('pages::connections.index')->call('toggle', $connection->id);
    expect($connection->fresh()->is_active)->toBeFalse();

    $page->call('delete', $connection->id);
    expect($connection->fresh())->toBeNull();
});

test('another team\'s connection cannot be changed or deleted', function (string $action) {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::connections.index')
        ->call($action, $this->otherConnection->id)
        ->assertNotFound();

    expect($this->otherConnection->fresh())->not->toBeNull()
        ->is_active->toBeTrue();
})->with(['toggle', 'delete']);
