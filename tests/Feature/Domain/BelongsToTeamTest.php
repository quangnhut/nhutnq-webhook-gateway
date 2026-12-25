<?php

use App\Enums\TeamRole;
use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use App\Support\CurrentTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('queries only return rows of the current team', function () {
    [$teamA, $teamB] = Team::factory()->count(2)->create();
    $sourceA = Source::factory()->for($teamA)->create();
    $sourceB = Source::factory()->for($teamB)->create();

    app(CurrentTeam::class)->set($teamA);

    expect(Source::pluck('id')->all())->toBe([$sourceA->id])
        ->and(Source::find($sourceB->id))->toBeNull();
});

test('queries are not filtered when there is no current team', function () {
    Source::factory()->count(2)->create();

    expect(Source::count())->toBe(2);
});

test('new records get the current team', function () {
    $team = Team::factory()->create();
    app(CurrentTeam::class)->set($team);

    $source = Source::factory()->make(['team_id' => null]);
    $source->save();

    expect($source->team_id)->toBe($team->id);
});

test('the current team follows the team in the url, not the user\'s saved team', function () {
    $user = User::factory()->create();
    $otherTeam = Team::factory()->create();
    $otherTeam->members()->attach($user, ['role' => TeamRole::Member->value]);

    $this->actingAs($user)->get(route('dashboard', ['current_team' => $otherTeam]))->assertOk();

    expect(app(CurrentTeam::class)->id())->toBe($otherTeam->id);
});

test('livewire requests from a team page re-check membership and set the current team', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Member->value]);

    $html = $this->actingAs($user)->get(route('dashboard', ['current_team' => $team]))->getContent();

    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = htmlspecialchars_decode($matches[1][0], ENT_QUOTES);
    $update = fn () => $this->postJson(route('default-livewire.update'), [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]],
    ], ['X-Livewire' => '1']);

    app()->forgetScopedInstances();
    $update()->assertOk();
    expect(app(CurrentTeam::class)->id())->toBe($team->id);

    $team->members()->detach($user);
    Livewire::flushState();
    $update()->assertForbidden();
});
