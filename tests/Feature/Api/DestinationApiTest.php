<?php

use App\Enums\ApiAbility;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->token = apiToken($this->team);
    $this->destination = Destination::factory()->for($this->team)->create([
        'name' => 'Billing',
        'custom_headers' => ['Authorization' => 'Bearer stored-header-value'],
    ]);
});

test('destinations are listed and shown without secrets', function () {
    withApiToken($this->token)->getJson('/api/v1/destinations')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.custom_header_names', ['Authorization'])
        ->assertDontSee('stored-header-value')
        ->assertDontSee($this->destination->signing_secret);

    withApiToken($this->token)->getJson('/api/v1/destinations/'.$this->destination->id)
        ->assertOk()
        ->assertJsonPath('data.name', 'Billing')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonMissingPath('data.signing_secret')
        ->assertJsonMissingPath('signing_secret');
});

test('a new destination\'s signing secret is returned once, on creation', function () {
    $response = withApiToken($this->token)->postJson('/api/v1/destinations', [
        'name' => 'Orders',
        'url' => 'https://93.184.216.34/hooks',
        'custom_headers' => ['X-Api-Key' => 'new-header-value'],
    ])->assertCreated()
        ->assertJsonPath('data.http_method', 'POST')
        ->assertJsonPath('data.max_attempts', 7)
        ->assertJsonPath('data.custom_header_names', ['X-Api-Key'])
        ->assertDontSee('new-header-value');

    $destination = Destination::query()->findOrFail($response->json('data.id'));
    expect($response->json('signing_secret'))->toBe($destination->signing_secret)->toStartWith('whsec_')
        ->and($destination->custom_headers)->toBe(['X-Api-Key' => 'new-header-value']);

    withApiToken($this->token)->getJson('/api/v1/destinations/'.$destination->id)->assertDontSee($destination->signing_secret);
});

test('a destination must have a public URL and valid custom headers', function (array $attributes, string $error) {
    withApiToken($this->token)->postJson('/api/v1/destinations', ['name' => 'x', 'url' => 'https://93.184.216.34/hooks', ...$attributes])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$error]);
})->with([
    'private address' => [['url' => 'http://10.0.0.1/hooks'], 'url'],
    'not http' => [['url' => 'ftp://93.184.216.34/'], 'url'],
    'reserved header' => [['custom_headers' => ['Webhook-Signature' => 'x']], 'custom_headers'],
    'header with a newline' => [['custom_headers' => ['X-Key' => "a\r\nb"]], 'custom_headers'],
    'headers as a list' => [['custom_headers' => ['X-Key']], 'custom_headers'],
    'same header twice' => [['custom_headers' => ['X-Key' => 'a', 'x-key' => 'b']], 'custom_headers'],
    'timeout too long' => [['timeout_seconds' => 31], 'timeout_seconds'],
]);

test('a destination can be changed, and custom headers are replaced as a whole', function () {
    withApiToken($this->token)->patchJson('/api/v1/destinations/'.$this->destination->id, ['timeout_seconds' => 20])
        ->assertOk()
        ->assertJsonPath('data.timeout_seconds', 20);

    expect($this->destination->fresh()->custom_headers)->toBe(['Authorization' => 'Bearer stored-header-value']);

    withApiToken($this->token)->patchJson('/api/v1/destinations/'.$this->destination->id, ['custom_headers' => null])->assertOk();

    expect($this->destination->fresh()->custom_headers)->toBeNull();
});

test('a destination with deliveries cannot be deleted', function () {
    Delivery::factory()->create(['team_id' => $this->team->id, 'destination_id' => $this->destination->id]);

    withApiToken($this->token)->deleteJson('/api/v1/destinations/'.$this->destination->id)->assertConflict();

    $unused = Destination::factory()->for($this->team)->create();
    withApiToken($this->token)->deleteJson('/api/v1/destinations/'.$unused->id)->assertNoContent();
});

test('a read-only token cannot change destinations', function () {
    withApiToken(apiToken($this->team, abilities: [ApiAbility::Read]))
        ->patchJson('/api/v1/destinations/'.$this->destination->id, ['name' => 'x'])
        ->assertForbidden();
});

test('another team\'s destination is not found', function () {
    $other = Destination::factory()->create();

    withApiToken($this->token)->getJson('/api/v1/destinations/'.$other->id)->assertNotFound();
    withApiToken($this->token)->patchJson('/api/v1/destinations/'.$other->id, ['name' => 'x'])->assertNotFound();
    withApiToken($this->token)->deleteJson('/api/v1/destinations/'.$other->id)->assertNotFound();
});
