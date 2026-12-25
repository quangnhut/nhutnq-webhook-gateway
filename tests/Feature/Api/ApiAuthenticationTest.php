<?php

use App\Enums\ApiAbility;
use App\Enums\TeamRole;
use App\Models\PersonalAccessToken;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->source = Source::factory()->for($this->team)->create();
});

test('a request without a token, or with an unknown one, is unauthenticated', function (?string $token) {
    $request = $token === null ? $this->withHeader('Accept', 'application/json') : withApiToken($token);

    $request->getJson('/api/v1/sources')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
})->with([null, 'not-a-token', '1|wrong']);

test('a request without an Accept header still gets JSON', function () {
    $this->get('/api/v1/sources')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
});

test('a revoked token stops working', function () {
    $token = apiToken($this->team);
    withApiToken($token)->getJson('/api/v1/sources')->assertOk();

    PersonalAccessToken::query()->delete();

    withApiToken($token)->getJson('/api/v1/sources')->assertUnauthorized();
});

test('a token stops working when its user leaves the team', function () {
    $token = apiToken($this->team, TeamRole::Admin);
    $this->team->members()->detach(PersonalAccessToken::sole()->tokenable_id);

    withApiToken($token)->getJson('/api/v1/sources')->assertUnauthorized();
});

test('a token without the route\'s ability is forbidden', function () {
    withApiToken(apiToken($this->team, abilities: [ApiAbility::Write, ApiAbility::Replay]))
        ->getJson('/api/v1/sources')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});

test('another team\'s record is not found, without naming the model', function () {
    $otherSource = Source::factory()->create();

    withApiToken(apiToken($this->team))
        ->getJson('/api/v1/sources/'.$otherSource->id)
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.']);
});

test('requests are rate limited per token', function () {
    config(['gateway.api_rate_limit_per_minute' => 2]);
    $token = apiToken($this->team);

    withApiToken($token)->getJson('/api/v1/sources')->assertOk();
    withApiToken($token)->getJson('/api/v1/sources')->assertOk();
    withApiToken($token)->getJson('/api/v1/sources')
        ->assertTooManyRequests()
        ->assertExactJson(['message' => 'Too many requests.'])
        ->assertHeader('Retry-After');

    withApiToken(apiToken($this->team))->getJson('/api/v1/sources')->assertOk();
});

test('lists are paginated with a cursor', function () {
    Source::factory()->count(2)->for($this->team)->sequence(fn ($sequence) => ['created_at' => now()->addSeconds($sequence->index + 1)])->create();
    $token = apiToken($this->team);

    $first = withApiToken($token)->getJson('/api/v1/sources?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonStructure(['data', 'links' => ['next', 'prev'], 'meta' => ['next_cursor', 'prev_cursor', 'per_page']]);

    withApiToken($token)->getJson($first->json('links.next'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.next_cursor', null);
});
