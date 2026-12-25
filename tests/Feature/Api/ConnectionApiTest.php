<?php

use App\Enums\ApiAbility;
use App\Models\Connection;
use App\Models\Destination;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->token = apiToken($this->team);
    $this->source = Source::factory()->for($this->team)->create();
    $this->destination = Destination::factory()->for($this->team)->create();
});

test('connections are listed and shown', function () {
    $connection = Connection::factory()->create(['team_id' => $this->team->id]);
    Connection::factory()->create();

    withApiToken($this->token)->getJson('/api/v1/connections')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $connection->id);
    withApiToken($this->token)->getJson('/api/v1/connections/'.$connection->id)->assertOk()->assertJsonPath('data.source_id', $connection->source_id);
});

test('a filter may nest five groups deep', function () {
    withApiToken($this->token)->postJson('/api/v1/connections', [
        'source_id' => $this->source->id,
        'destination_id' => $this->destination->id,
        'filter' => nestedFilter(5),
    ])->assertCreated();
});

test('a connection can be created with a filter', function () {
    $filter = ['all' => [
        ['path' => 'body.type', 'op' => 'in', 'value' => ['invoice.paid', 'invoice.failed']],
        ['any' => [['path' => 'headers.x-env', 'op' => 'eq', 'value' => 'live'], ['path' => 'body.livemode', 'op' => 'exists']]],
    ]];

    $response = withApiToken($this->token)->postJson('/api/v1/connections', [
        'source_id' => $this->source->id,
        'destination_id' => $this->destination->id,
        'filter' => $filter,
    ])->assertCreated()
        ->assertJsonPath('data.filter', $filter)
        ->assertJsonPath('data.is_active', true);

    expect(Connection::query()->findOrFail($response->json('data.id')))->team_id->toBe($this->team->id)->filter->toBe($filter);
});

test('a connection must link the team\'s own source and destination, once', function () {
    Connection::factory()->create(['team_id' => $this->team->id, 'source_id' => $this->source->id, 'destination_id' => $this->destination->id]);

    withApiToken($this->token)->postJson('/api/v1/connections', ['source_id' => $this->source->id, 'destination_id' => $this->destination->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['destination_id']);

    withApiToken($this->token)->postJson('/api/v1/connections', ['source_id' => Source::factory()->create()->id, 'destination_id' => Destination::factory()->create()->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['source_id', 'destination_id']);
});

/**
 * A filter whose groups nest the given number of levels deep.
 *
 * @return array<string, mixed>
 */
function nestedFilter(int $depth): array
{
    $node = ['path' => 'body', 'op' => 'exists'];

    for ($level = 0; $level < $depth; $level++) {
        $node = ['all' => [$node]];
    }

    return $node;
}

test('a filter that the router does not understand is rejected', function (mixed $filter) {
    withApiToken($this->token)->postJson('/api/v1/connections', [
        'source_id' => $this->source->id,
        'destination_id' => $this->destination->id,
        'filter' => $filter,
    ])->assertUnprocessable()->assertJsonValidationErrors(['filter']);
})->with([
    'not a group' => [['path' => 'body.type', 'op' => 'eq', 'value' => 'x']],
    'empty group' => [['all' => []]],
    'unknown op' => [['all' => [['path' => 'body.type', 'op' => 'gt', 'value' => 1]]]],
    'bad path' => [['all' => [['path' => 'query.type', 'op' => 'eq', 'value' => 1]]]],
    'missing value' => [['all' => [['path' => 'body.type', 'op' => 'eq']]]],
    'in without a list' => [['all' => [['path' => 'body.type', 'op' => 'in', 'value' => 'x']]]],
    'too deep' => [nestedFilter(6)],
    'a string' => ['invoice.paid'],
]);

test('a connection\'s filter and active flag can be changed, and it can be deleted', function () {
    $connection = Connection::factory()->create(['team_id' => $this->team->id]);

    withApiToken($this->token)->patchJson('/api/v1/connections/'.$connection->id, ['is_active' => false, 'filter' => null])
        ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.filter', null);

    withApiToken($this->token)->deleteJson('/api/v1/connections/'.$connection->id)->assertNoContent();

    expect(Connection::query()->whereKey($connection->id)->exists())->toBeFalse();
});

test('a read-only token cannot create connections', function () {
    withApiToken(apiToken($this->team, abilities: [ApiAbility::Read]))
        ->postJson('/api/v1/connections', ['source_id' => $this->source->id, 'destination_id' => $this->destination->id])
        ->assertForbidden();
});

test('another team\'s connection is not found, nor is a connection id that is not a number', function () {
    $other = Connection::factory()->create();

    withApiToken($this->token)->getJson('/api/v1/connections/'.$other->id)->assertNotFound();
    withApiToken($this->token)->patchJson('/api/v1/connections/'.$other->id, ['is_active' => false])->assertNotFound();
    withApiToken($this->token)->deleteJson('/api/v1/connections/'.$other->id)->assertNotFound();
    withApiToken($this->token)->getJson('/api/v1/connections/abc')->assertNotFound();

    expect($other->fresh()->is_active)->toBeTrue();
});
