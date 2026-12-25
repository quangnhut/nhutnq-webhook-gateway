<?php

use App\Actions\ApiTokens\CreateApiToken;
use App\Enums\ApiAbility;
use App\Enums\TeamRole;
use App\Models\AuditLog;
use App\Models\PersonalAccessToken;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->admin = memberOf($this->team, TeamRole::Admin);
});

function tokensPage(Team $team, $user)
{
    inTeam($team);

    return Livewire::actingAs($user)->test('pages::api-tokens.index');
}

test('an admin creates a token for the team, shown once, and stored hashed', function () {
    $page = tokensPage($this->team, $this->admin)
        ->set('name', 'CI replays')
        ->set('abilities', ['read', 'replay'])
        ->call('create')
        ->assertHasNoErrors();

    $plainText = $page->get('plainTextToken');
    $token = PersonalAccessToken::sole();

    expect($plainText)->toStartWith($token->id.'|')
        ->and($token->token)->toBe(hash('sha256', explode('|', $plainText, 2)[1]))
        ->and($token->team_id)->toBe($this->team->id)
        ->and($token->tokenable_id)->toBe($this->admin->id)
        ->and($token->abilities)->toBe(['read', 'replay']);

    $page->call('$refresh')->assertSet('plainTextToken', null)->assertDontSee($plainText);

    expect(AuditLog::query()->where('action', 'api_token.created')->sole())
        ->user_id->toBe($this->admin->id)
        ->meta->toBe(['name' => 'CI replays', 'abilities' => ['read', 'replay']]);
});

test('a token needs a name and known abilities', function () {
    tokensPage($this->team, $this->admin)
        ->set('name', '')
        ->set('abilities', ['admin'])
        ->call('create')
        ->assertHasErrors(['name', 'abilities.0']);

    tokensPage($this->team, $this->admin)
        ->set('name', 'x')
        ->set('abilities', [])
        ->call('create')
        ->assertHasErrors(['abilities']);

    expect(PersonalAccessToken::count())->toBe(0);
});

test('an admin can revoke a token of the team', function () {
    $owner = memberOf($this->team, TeamRole::Owner);
    $token = app(CreateApiToken::class)->handle($owner, $this->team, 'deploy', [ApiAbility::Read])->accessToken;

    tokensPage($this->team, $this->admin)->assertSee('deploy')->call('revoke', $token->id);

    expect(PersonalAccessToken::count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'api_token.revoked')->sole()->user_id)->toBe($this->admin->id);
});

test('a member cannot open the tokens page', function () {
    $this->actingAs(memberOf($this->team, TeamRole::Member))
        ->get(route('api-tokens.index', ['current_team' => $this->team]))
        ->assertForbidden();
});

test('another team\'s tokens are not listed and cannot be revoked', function () {
    $otherTeam = Team::factory()->create();
    $otherOwner = memberOf($otherTeam, TeamRole::Owner);
    $otherToken = app(CreateApiToken::class)->handle($otherOwner, $otherTeam, 'other team token', [ApiAbility::Read])->accessToken;

    tokensPage($this->team, $this->admin)
        ->assertDontSee('other team token')
        ->call('revoke', $otherToken->id)
        ->assertNotFound();

    expect(PersonalAccessToken::count())->toBe(1);
});
