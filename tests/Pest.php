<?php

use App\Actions\ApiTokens\CreateApiToken;
use App\Enums\ApiAbility;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\Event;
use App\Models\Team;
use App\Models\User;
use App\Payloads\MongoPayloadStore;
use App\Support\CurrentTeam;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use MongoDB\Collection;
use MongoDB\Laravel\Connection;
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

/**
 * The MongoDB payloads collection of the test database, emptied first. Tests that store payloads in MongoDB
 * call it in beforeEach, because RefreshDatabase only resets PostgreSQL.
 */
function emptyMongoPayloads(): Collection
{
    /** @var Connection $connection */
    $connection = DB::connection('mongodb');
    $payloads = $connection->getCollection('payloads');
    $payloads->deleteMany([]);

    return $payloads;
}

/**
 * Move the event's body from the events table to MongoDB, as the migration command does.
 */
function moveToMongo(Event $event): Event
{
    app(MongoPayloadStore::class)->put($event, (string) $event->body);
    $event->forceFill(['body' => null])->save();

    return $event;
}
