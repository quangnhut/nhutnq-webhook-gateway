<?php

use App\Jobs\RouteEvent;
use App\Models\Event;
use App\Models\Source;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->source = Source::factory()->create();
});

/**
 * Send a raw webhook body to the ingest endpoint.
 *
 * @param  array<string, string>  $headers
 */
function ingest(string $token, string $body, array $headers = [], string $method = 'POST'): TestResponse
{
    $test = test();

    return $test->call($method, '/in/'.$token, [], [], [], $test->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), $body);
}

test('a valid webhook is accepted and stored byte for byte', function (string $body) {
    $response = ingest($this->source->ingest_token, $body, ['X-Provider' => 'acme']);

    $event = Event::sole();
    $response->assertStatus(202)->assertExactJson(['id' => $event->id]);

    expect($event->fresh()->body)->toBe($body)
        ->and($event->team_id)->toBe($this->source->team_id)
        ->and($event->method)->toBe('POST')
        ->and($event->content_type)->toBe('application/json')
        ->and($event->size_bytes)->toBe(strlen($body))
        ->and($event->idempotency_key)->toBe(hash('sha256', $body))
        ->and($event->headers['x-provider'])->toBe(['acme'])
        ->and(DB::table('events')->where('id', $event->id)->value(DB::raw("encode(body, 'hex')")))->toBe(bin2hex($body));
})->with([
    'unicode and odd spacing' => "{ \"name\" :  \"Zoë 🚀\",\n\t\"amount\":1.50 ,\"empty\":{} }\r\n",
    'null bytes and invalid utf-8' => "\x00\xff\xfe binary \x00",
    'text that looks like bytea hex' => '\x7b7d not hex',
]);

test('put and patch are accepted, other methods are not', function () {
    ingest($this->source->ingest_token, '{"a":1}', method: 'PUT')->assertStatus(202);
    ingest($this->source->ingest_token, '{"a":2}', method: 'PATCH')->assertStatus(202);
    $this->get('/in/'.$this->source->ingest_token)->assertStatus(405);

    expect(Event::pluck('method')->sort()->values()->all())->toBe(['PATCH', 'PUT']);
});

test('the same body twice is stored once and the second response is 200', function () {
    $first = ingest($this->source->ingest_token, '{"id":"evt_1"}');
    $second = ingest($this->source->ingest_token, '{"id":"evt_1"}');

    $first->assertStatus(202);
    $second->assertStatus(200)->assertExactJson(['id' => $first->json('id')]);
    expect(Event::count())->toBe(1);
    Queue::assertPushed(RouteEvent::class, 1);
});

test('the idempotency header is used as the key when configured', function () {
    $this->source->update(['idempotency_header' => 'Idempotency-Key']);

    ingest($this->source->ingest_token, '{"try":1}', ['Idempotency-Key' => 'order-42'])->assertStatus(202);
    ingest($this->source->ingest_token, '{"try":2}', ['Idempotency-Key' => 'order-42'])->assertStatus(200);
    ingest($this->source->ingest_token, '{"try":3}')->assertStatus(202);

    expect(Event::pluck('idempotency_key')->all())->toContain('order-42', hash('sha256', '{"try":3}'))
        ->and(Event::count())->toBe(2);
});

test('an idempotency key longer than 255 characters is rejected', function () {
    $this->source->update(['idempotency_header' => 'Idempotency-Key']);

    ingest($this->source->ingest_token, '{}', ['Idempotency-Key' => str_repeat('k', 256)])->assertStatus(400);

    expect(Event::count())->toBe(0);
});

test('the same key on another source is a different event', function () {
    $otherSource = Source::factory()->create();

    ingest($this->source->ingest_token, '{"same":true}')->assertStatus(202);
    ingest($otherSource->ingest_token, '{"same":true}')->assertStatus(202);

    expect(Event::count())->toBe(2);
});

test('unknown and inactive tokens get the same 404', function () {
    $inactive = Source::factory()->create(['is_active' => false]);

    $unknown = ingest('no-such-token', '{}');
    $disabled = ingest($inactive->ingest_token, '{}');

    $unknown->assertNotFound();
    $disabled->assertNotFound();
    expect($disabled->getContent())->toBe($unknown->getContent())
        ->and(Event::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a body over the size limit is rejected', function () {
    config(['gateway.max_body_bytes' => 100]);

    ingest($this->source->ingest_token, str_repeat('a', 101))->assertStatus(413);
    ingest($this->source->ingest_token, '{}', ['Content-Length' => '5000'])->assertStatus(413);
    ingest($this->source->ingest_token, str_repeat('a', 100))->assertStatus(202);

    expect(Event::count())->toBe(1);
});

test('credential headers are not stored', function () {
    ingest($this->source->ingest_token, '{}', [
        'Authorization' => 'Bearer secret-token',
        'Cookie' => 'session=abc',
        'Proxy-Authorization' => 'Basic cHJveHk=',
        'Stripe-Signature' => 't=1,v1=abc',
    ])->assertStatus(202);

    $headers = Event::sole()->headers;
    expect($headers)->not->toHaveKeys(['authorization', 'cookie', 'proxy-authorization'])
        ->and($headers['stripe-signature'])->toBe(['t=1,v1=abc'])
        ->and(json_encode($headers))->not->toContain('secret-token');
});

test('the event is queued for routing once', function () {
    ingest($this->source->ingest_token, '{}')->assertStatus(202);

    Queue::assertPushed(RouteEvent::class, fn (RouteEvent $job) => $job->eventId === Event::sole()->id);
    Queue::assertPushed(RouteEvent::class, 1);
});

test('ingest needs no session or csrf token', function () {
    $response = ingest($this->source->ingest_token, '{}');

    $response->assertStatus(202)->assertCookieMissing(config('session.cookie'));
});

test('a source over its rate limit gets 429', function () {
    config(['gateway.ingest_rate_limit_per_second' => 3]);
    $otherSource = Source::factory()->create();

    foreach (range(1, 3) as $i) {
        ingest($this->source->ingest_token, "{\"n\":{$i}}")->assertStatus(202);
    }

    ingest($this->source->ingest_token, '{"n":4}')->assertStatus(429)->assertExactJson(['message' => 'Too many requests.']);
    ingest($otherSource->ingest_token, '{"n":4}')->assertStatus(202);

    $this->travel(2)->seconds();
    ingest($this->source->ingest_token, '{"n":5}')->assertStatus(202);

    expect(Event::where('source_id', $this->source->id)->count())->toBe(4);
});

test('unknown tokens are rate limited too', function () {
    config(['gateway.ingest_rate_limit_per_second' => 2]);

    ingest('no-such-token', '{}')->assertNotFound();
    ingest('no-such-token', '{}')->assertNotFound();
    ingest('no-such-token', '{}')->assertStatus(429);
});
