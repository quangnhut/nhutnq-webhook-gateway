<?php

use App\Enums\DeliveryStatus;
use App\Enums\SourceVerifier;
use App\Enums\TeamRole;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Event;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->member = memberOf($this->team, TeamRole::Member);
});

test('a member sees the event\'s headers, body and every attempt of every delivery', function () {
    $event = Event::factory()->create([
        'team_id' => $this->team->id,
        'headers' => ['x-provider-event' => ['invoice.paid']],
        'body' => '{"type":"invoice.paid","amount":1.50,"meta":{}}',
    ]);
    $delivery = Delivery::factory()->create(['team_id' => $this->team->id, 'event_id' => $event->id, 'status' => DeliveryStatus::Succeeded, 'attempt_count' => 2]);
    DeliveryAttempt::factory()->for($delivery)->create(['attempt_number' => 1, 'response_status' => 503, 'response_body_snippet' => 'try later', 'response_headers' => ['retry-after' => ['30']]]);
    DeliveryAttempt::factory()->for($delivery)->create(['attempt_number' => 2, 'response_status' => null, 'error' => 'Connection timed out']);

    $this->actingAs($this->member)
        ->get(route('events.show', ['current_team' => $this->team, 'event' => $event]))
        ->assertOk()
        ->assertSeeInOrder(['x-provider-event', 'invoice.paid'])
        ->assertSee("{\n    \"type\": \"invoice.paid\",\n    \"amount\": 1.5,\n    \"meta\": {}\n}")
        ->assertSee('{"type":"invoice.paid","amount":1.50,"meta":{}}')
        ->assertSee($delivery->destination->name)
        ->assertSeeInOrder(['#1', '503', 'retry-after', '30', 'try later', '#2', 'Connection timed out']);
});

test('a body that is not JSON is shown raw, with invalid bytes replaced', function () {
    $event = Event::factory()->create(['team_id' => $this->team->id, 'body' => "plain \xFF text", 'content_type' => 'text/plain']);

    $this->actingAs($this->member)
        ->get(route('events.show', ['current_team' => $this->team, 'event' => $event]))
        ->assertOk()
        ->assertDontSee('data-test="pretty-body"', false)
        ->assertSee('plain ? text')
        ->assertSee('not valid UTF-8');
});

test('a body kept in mongodb is shown, and an expired one says so', function () {
    $payloads = emptyMongoPayloads();
    $kept = moveToMongo(Event::factory()->create(['team_id' => $this->team->id, 'body' => '{"kept":"from mongo"}']));
    $expired = moveToMongo(Event::factory()->create(['team_id' => $this->team->id, 'body' => '{"gone":"from mongo"}']));
    $payloads->deleteOne(['_id' => $expired->id]);

    $this->actingAs($this->member)
        ->get(route('events.show', ['current_team' => $this->team, 'event' => $kept]))
        ->assertOk()
        ->assertSee('from mongo')
        ->assertDontSee('data-test="payload-expired"', false);

    $this->actingAs($this->member)
        ->get(route('events.show', ['current_team' => $this->team, 'event' => $expired]))
        ->assertOk()
        ->assertSee('data-test="payload-expired"', false)
        ->assertSee('The payload of this event has expired.')
        ->assertDontSee('data-test="raw-body"', false);
});

test('an event of another team is not found', function () {
    $otherEvent = Event::factory()->create();

    $this->actingAs($this->member)
        ->get(route('events.show', ['current_team' => $this->team, 'event' => $otherEvent]))
        ->assertNotFound();
});

test('the event page does not show any secret', function () {
    Http::preventStrayRequests();
    Http::fake(['receiver.test/*' => Http::response('ok')]);
    $connection = Connection::factory()->create(['team_id' => $this->team->id]);
    $connection->source->update(['verifier' => SourceVerifier::HmacSha256, 'verifier_secret' => 'verifier-secret-value']);
    $connection->destination->update([
        'url' => 'https://receiver.test/hooks',
        'custom_headers' => ['Authorization' => 'Bearer custom-header-value'],
    ]);
    $body = '{"type":"invoice.paid"}';

    $this->call('POST', $connection->source->ingestUrl(), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'verifier-secret-value'),
        'HTTP_AUTHORIZATION' => 'Bearer sender-credential-value',
    ], $body)->assertAccepted();

    $event = Event::sole();
    expect($event->deliveries()->sole()->attempts)->toHaveCount(1);

    $this->actingAs($this->member)
        ->get(route('events.show', ['current_team' => $this->team, 'event' => $event]))
        ->assertOk()
        ->assertSee('[redacted]')
        ->assertDontSee('verifier-secret-value')
        ->assertDontSee('custom-header-value')
        ->assertDontSee('sender-credential-value')
        ->assertDontSee($connection->destination->signing_secret)
        ->assertDontSee(substr($connection->destination->signing_secret, 6))
        ->assertDontSee($connection->source->ingest_token);
});
