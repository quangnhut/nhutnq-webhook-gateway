<?php

use App\Enums\ApiAbility;
use App\Enums\SourceVerifier;
use App\Enums\TeamRole;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->token = apiToken($this->team);
    $this->source = Source::factory()->for($this->team)->create([
        'name' => 'Stripe',
        'verifier' => SourceVerifier::Stripe,
        'verifier_secret' => 'whsec_stored-secret',
    ]);
    $this->otherSource = Source::factory()->create();
});

test('the list shows only the team\'s sources, without secrets', function () {
    withApiToken($this->token)->getJson('/api/v1/sources')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->source->id)
        ->assertJsonPath('data.0.has_verifier_secret', true)
        ->assertJsonMissingPath('data.0.verifier_secret')
        ->assertDontSee('stored-secret');
});

test('a source can be shown', function () {
    withApiToken($this->token)->getJson('/api/v1/sources/'.$this->source->id)
        ->assertOk()
        ->assertJsonPath('data.name', 'Stripe')
        ->assertJsonPath('data.verifier', 'stripe')
        ->assertJsonPath('data.ingest_url', $this->source->ingestUrl());
});

test('a source can be created, and its secret is not returned', function () {
    $response = withApiToken($this->token)->postJson('/api/v1/sources', [
        'name' => 'GitHub',
        'verifier' => 'github',
        'verifier_secret' => 'new-secret-value',
        'idempotency_header' => 'X-GitHub-Delivery',
    ])->assertCreated()
        ->assertJsonPath('data.name', 'GitHub')
        ->assertJsonPath('data.has_verifier_secret', true)
        ->assertJsonPath('data.is_active', true)
        ->assertDontSee('new-secret-value');

    $source = Source::query()->findOrFail($response->json('data.id'));
    expect($source->team_id)->toBe($this->team->id)
        ->and($source->verifier_secret)->toBe('new-secret-value')
        ->and($source->ingest_token)->toHaveLength(40);
});

test('a source with a verifier needs a secret', function () {
    withApiToken($this->token)->postJson('/api/v1/sources', ['name' => 'GitHub', 'verifier' => 'github'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['verifier_secret'])
        ->assertJsonStructure(['message', 'errors']);
});

test('a source can be changed field by field, keeping its secret', function () {
    withApiToken($this->token)->patchJson('/api/v1/sources/'.$this->source->id, ['name' => 'Stripe live', 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.name', 'Stripe live')
        ->assertJsonPath('data.is_active', false);

    expect($this->source->fresh())->verifier_secret->toBe('whsec_stored-secret')->verifier->toBe(SourceVerifier::Stripe);

    withApiToken($this->token)->patchJson('/api/v1/sources/'.$this->source->id, ['verifier' => 'github'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['verifier_secret']);

    withApiToken($this->token)->patchJson('/api/v1/sources/'.$this->source->id, ['verifier' => 'none'])->assertOk();

    expect($this->source->fresh()->verifier_secret)->toBeNull();
});

test('a source can be deleted, unless it has received events', function () {
    Event::factory()->for($this->source)->create(['team_id' => $this->team->id]);

    withApiToken($this->token)->deleteJson('/api/v1/sources/'.$this->source->id)->assertConflict()->assertJsonStructure(['message']);

    $unused = Source::factory()->for($this->team)->create();
    withApiToken($this->token)->deleteJson('/api/v1/sources/'.$unused->id)->assertNoContent();

    expect(Source::query()->whereKey($unused->id)->exists())->toBeFalse();
});

test('a read-only token cannot change sources', function () {
    $token = apiToken($this->team, abilities: [ApiAbility::Read]);

    withApiToken($token)->postJson('/api/v1/sources', ['name' => 'x', 'verifier' => 'none'])->assertForbidden();
    withApiToken($token)->patchJson('/api/v1/sources/'.$this->source->id, ['name' => 'x'])->assertForbidden();
    withApiToken($token)->deleteJson('/api/v1/sources/'.$this->source->id)->assertForbidden();

    expect($this->source->fresh()->name)->toBe('Stripe');
});

test('a member\'s token cannot change sources, whatever its abilities', function () {
    withApiToken(apiToken($this->team, TeamRole::Member))
        ->patchJson('/api/v1/sources/'.$this->source->id, ['name' => 'x'])
        ->assertForbidden();
});

test('another team\'s source cannot be read, changed or deleted', function () {
    $id = $this->otherSource->id;

    withApiToken($this->token)->getJson("/api/v1/sources/{$id}")->assertNotFound();
    withApiToken($this->token)->patchJson("/api/v1/sources/{$id}", ['name' => 'x'])->assertNotFound();
    withApiToken($this->token)->deleteJson("/api/v1/sources/{$id}")->assertNotFound();

    expect($this->otherSource->fresh())->not->toBeNull();
});
