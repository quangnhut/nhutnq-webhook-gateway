<?php

use App\Enums\SourceVerifier;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->connection = Connection::factory()->create(['team_id' => $this->team->id]);
    $this->source = $this->connection->source;
});

function sendTestEvent(Source $source, $user)
{
    inTeam($source->team);

    return Livewire::actingAs($user)->test('pages::sources.show', ['source' => $source])->call('sendTestEvent');
}

test('a test event is signed, stored byte-exact and routed', function (SourceVerifier $verifier) {
    $this->source->update(['verifier' => $verifier, 'verifier_secret' => $verifier === SourceVerifier::None ? null : 'verifier-secret']);

    $page = sendTestEvent($this->source, $this->owner);

    $event = Event::sole();
    $page->assertRedirect(route('events.show', ['current_team' => $this->team, 'event' => $event]));

    expect(json_decode($event->body, true))->toMatchArray(['type' => 'gateway.test'])
        ->and($event->source_id)->toBe($this->source->id)
        ->and($event->headers['content-type'])->toBe(['application/json']);

    // The stored headers and bytes still pass the source's signature check.
    $request = Request::create('/', 'POST', content: $event->body);
    $request->headers->add($event->headers);
    expect($verifier->verifier()->verify($request, $event->body, 'verifier-secret'))->toBeTrue();

    expect(Delivery::sole())->event_id->toBe($event->id)->destination_id->toBe($this->connection->destination_id);
    Queue::assertPushed(DeliverWebhook::class);
})->with(SourceVerifier::cases());

test('each test event is a new event', function () {
    sendTestEvent($this->source, $this->owner);
    sendTestEvent($this->source, $this->owner);

    expect(Event::count())->toBe(2);
});

test('the source\'s idempotency header carries the test event id', function () {
    $this->source->update(['idempotency_header' => 'Idempotency-Key']);

    sendTestEvent($this->source, $this->owner);

    $event = Event::sole();
    expect($event->idempotency_key)->toBe(json_decode($event->body, true)['id'])->toStartWith('evt_test_');
});

test('a test event without the verifier secret fails the signature check', function () {
    $this->source->update(['verifier' => SourceVerifier::Github, 'verifier_secret' => null]);

    sendTestEvent($this->source, $this->owner)->assertNoRedirect();

    expect(Event::count())->toBe(0);
});

test('an inactive source does not accept a test event', function () {
    $this->source->update(['is_active' => false]);

    sendTestEvent($this->source, $this->owner)->assertNoRedirect();

    expect(Event::count())->toBe(0);
});

test('a member cannot send a test event', function () {
    sendTestEvent($this->source, memberOf($this->team, TeamRole::Member))->assertForbidden();

    expect(Event::count())->toBe(0);
});
