<?php

use App\Enums\TeamRole;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Tests broadcast with the null driver, which authorizes nothing: check the channels with the real one.
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');

    $this->team = Team::factory()->create();
});

function authorizeChannel(string $channel)
{
    return test()->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
}

test('a team member can listen on the team channel', function (TeamRole $role) {
    $this->actingAs(memberOf($this->team, $role));

    authorizeChannel('private-team.'.$this->team->id)->assertOk()->assertJsonStructure(['auth']);
})->with([TeamRole::Owner, TeamRole::Admin, TeamRole::Member]);

test('someone outside the team cannot listen on the team channel', function () {
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner));

    authorizeChannel('private-team.'.$this->team->id)->assertForbidden();
});

test('a guest cannot listen on the team channel', function () {
    authorizeChannel('private-team.'.$this->team->id)->assertForbidden();
});
