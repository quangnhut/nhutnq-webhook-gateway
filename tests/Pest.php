<?php

use App\Actions\ApiTokens\CreateApiToken;
use App\Enums\ApiAbility;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\Team;
use App\Models\User;
use App\Support\CurrentTeam;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/**
 * Create a user with the given role on the team.
 */
function memberOf(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user;
}

/**
 * Make the team current, as EnsureTeamMembership does for a request to a team page.
 */
function inTeam(Team $team): void
{
    app(CurrentTeam::class)->set($team);
    URL::defaults(['current_team' => $team->slug]);
}

/**
 * Run the delivery job now, as a queue worker would, even while the queue is faked.
 */
function deliverNow(string $deliveryId): void
{
    app()->call([new DeliverWebhook($deliveryId), 'handle']);
}

/**
 * Create an API token for a new member of the team with the given role, and return its plain text.
 *
 * @param  list<ApiAbility>|null  $abilities  all abilities when null
 */
function apiToken(Team $team, TeamRole $role = TeamRole::Owner, ?array $abilities = null): string
{
    return app(CreateApiToken::class)->handle(memberOf($team, $role), $team, 'test token', $abilities ?? ApiAbility::cases())->plainTextToken;
}

/**
 * Send the next request with the given API token, forgetting the user of an earlier request in the same test.
 */
function withApiToken(string $token): TestCase
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->withHeader('Accept', 'application/json');
}
