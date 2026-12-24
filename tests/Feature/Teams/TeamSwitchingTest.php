<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('visiting another of your teams switches the current team', function () {
    $user = User::factory()->create();
    $other = Team::factory()->create();
    $other->members()->attach($user, ['role' => TeamRole::Member->value]);

    $this->actingAs($user)
        ->get(route('dashboard', ['current_team' => $other]))
        ->assertOk();

    expect($user->fresh()->current_team_id)->toBe($other->id);
});

test('a user cannot open or switch to a team they do not belong to', function () {
    $user = User::factory()->create();
    $personalTeamId = $user->current_team_id;
    $stranger = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard', ['current_team' => $stranger->currentTeam]))
        ->assertForbidden();

    expect($user->fresh()->current_team_id)->toBe($personalTeamId);
});
