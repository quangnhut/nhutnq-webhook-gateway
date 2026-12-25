<?php

use App\Enums\ApiAbility;
use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->token = apiToken($this->team, abilities: [ApiAbility::Read]);
    $this->source = Source::factory()->for($this->team)->create();
    $this->otherEvent = Event::factory()->create(['idempotency_key' => 'shared-key']);
});

test('events are listed newest first, without bodies, and only the team\'s', function () {
    $older = Event::factory()->for($this->source)->create(['team_id' => $this->team->id, 'received_at' => now()->subMinute()]);
    $newer = Event::factory()->for($this->source)->create(['team_id' => $this->team->id]);

    withApiToken($this->token)->getJson('/api/v1/events')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$newer->id, $older->id])
        ->assertJsonMissingPath('data.0.body')
        ->assertJsonMissingPath('data.0.deliveries');
});

test('events can be filtered and searched like in the UI', function () {
    $failed = Event::factory()->for($this->source)->create(['team_id' => $this->team->id, 'idempotency_key' => 'shared-key']);
    Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $failed->id, 'status' => DeliveryStatus::Failed]);
    $unrouted = Event::factory()->create(['team_id' => $this->team->id, 'received_at' => now()->subDays(3)]);

    withApiToken($this->token)->getJson('/api/v1/events?status=failed')->assertJsonPath('data.*.id', [$failed->id]);
    withApiToken($this->token)->getJson('/api/v1/events?status=none')->assertJsonPath('data.*.id', [$unrouted->id]);
    withApiToken($this->token)->getJson('/api/v1/events?source_id='.$this->source->id)->assertJsonPath('data.*.id', [$failed->id]);
    withApiToken($this->token)->getJson('/api/v1/events?search=shared-key')->assertJsonPath('data.*.id', [$failed->id]);
    withApiToken($this->token)->getJson('/api/v1/events?to='.now()->subDays(2)->toDateString())->assertJsonPath('data.*.id', [$unrouted->id]);
    withApiToken($this->token)->getJson('/api/v1/events?search='.$this->otherEvent->id)->assertJsonCount(0, 'data');
});

test('invalid filters are rejected', function () {
    withApiToken($this->token)->getJson('/api/v1/events?status=lost&from=yesterday')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'from']);
});

test('an event is shown with its body and deliveries', function () {
    $event = Event::factory()->for($this->source)->create(['team_id' => $this->team->id, 'body' => '{"amount":1.50}']);
    $delivery = Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $event->id]);

    withApiToken($this->token)->getJson('/api/v1/events/'.$event->id)
        ->assertOk()
        ->assertJsonPath('data.body', '{"amount":1.50}')
        ->assertJsonPath('data.body_encoding', 'utf8')
        ->assertJsonPath('data.deliveries.0.id', $delivery->id);
});

test('a body that is not UTF-8 is returned in base64', function () {
    $event = Event::factory()->for($this->source)->create(['team_id' => $this->team->id, 'body' => "\xFF\x00binary"]);

    withApiToken($this->token)->getJson('/api/v1/events/'.$event->id)
        ->assertOk()
        ->assertJsonPath('data.body', base64_encode("\xFF\x00binary"))
        ->assertJsonPath('data.body_encoding', 'base64');
});

test('a body kept in mongodb is returned, and an expired one is null', function () {
    $payloads = emptyMongoPayloads();
    $kept = moveToMongo(Event::factory()->for($this->source)->create(['team_id' => $this->team->id, 'body' => '{"kept":true}']));
    $expired = moveToMongo(Event::factory()->for($this->source)->create(['team_id' => $this->team->id]));
    $payloads->deleteOne(['_id' => $expired->id]);

    withApiToken($this->token)->getJson('/api/v1/events/'.$kept->id)
        ->assertOk()
        ->assertJsonPath('data.body', '{"kept":true}')
        ->assertJsonPath('data.body_encoding', 'utf8');

    withApiToken($this->token)->getJson('/api/v1/events/'.$expired->id)
        ->assertOk()
        ->assertJsonPath('data.id', $expired->id)
        ->assertJsonPath('data.body', null)
        ->assertJsonPath('data.body_encoding', null);
});

test('another team\'s event is not found', function () {
    withApiToken($this->token)->getJson('/api/v1/events/'.$this->otherEvent->id)->assertNotFound();
});
