<?php

use App\Enums\DeliveryStatus;
use App\Enums\HttpMethod;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->freezeSecond();
});

/**
 * @param  array<string, mixed>  $destination
 * @param  array<string, mixed>  $event
 */
function pendingDelivery(array $destination = [], array $event = []): Delivery
{
    $delivery = Delivery::factory()->create();
    $delivery->destination->forceFill($destination)->save();
    $delivery->event->forceFill($event)->save();

    return $delivery->fresh();
}

/**
 * Check a Standard Webhooks signature header the way a receiver would, without the app's code.
 */
function signatureIsValid(string $header, string $secret, string $id, string $timestamp, string $body): bool
{
    $key = base64_decode(substr($secret, strlen('whsec_')));
    $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$body, $key, true));

    foreach (explode(' ', $header) as $signature) {
        [$version, $value] = explode(',', $signature, 2);

        if ($version === 'v1' && hash_equals($expected, $value)) {
            return true;
        }
    }

    return false;
}

function onlyAttempt(Delivery $delivery): DeliveryAttempt
{
    expect($delivery->attempts)->toHaveCount(1);

    return $delivery->attempts->first();
}

it('sends the original body and content type with the destination method and headers', function () {
    $body = "{\"type\": \"invoice.paid\",  \"amount\": 1.50}\n\x00\xff";
    $delivery = pendingDelivery(
        ['url' => 'https://receiver.test/hooks?x=1', 'http_method' => HttpMethod::Put, 'custom_headers' => ['X-Api-Key' => 'key-123']],
        ['body' => $body, 'content_type' => 'application/vnd.custom+json; charset=utf-8'],
    );
    Http::fake(['receiver.test/*' => Http::response('ok')]);

    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->url() === 'https://receiver.test/hooks?x=1'
        && $request->body() === $body
        && $request->header('Content-Type') === ['application/vnd.custom+json; charset=utf-8']
        && $request->header('X-Api-Key') === ['key-123']);
});

it('signs the request so an independent receiver can verify it', function () {
    $delivery = pendingDelivery();
    $destination = $delivery->destination;
    $event = $delivery->event;
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertSent(function (Request $request) use ($destination, $event) {
        $timestamp = $request->header('webhook-timestamp')[0];

        return $request->header('webhook-id') === [$event->id]
            && $timestamp === (string) now()->getTimestamp()
            && signatureIsValid($request->header('webhook-signature')[0], $destination->signing_secret, $event->id, $timestamp, $event->body);
    });
});

it('signs with both secrets while the secret is being rotated', function () {
    $previous = Destination::newSigningSecret();
    $delivery = pendingDelivery(['previous_signing_secret' => $previous]);
    $destination = $delivery->destination;
    $event = $delivery->event;
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertSent(function (Request $request) use ($destination, $event, $previous) {
        $header = $request->header('webhook-signature')[0];
        $timestamp = $request->header('webhook-timestamp')[0];
        [$new, $old] = explode(' ', $header);

        return signatureIsValid($new, $destination->signing_secret, $event->id, $timestamp, $event->body)
            && signatureIsValid($old, $previous, $event->id, $timestamp, $event->body)
            && ! signatureIsValid($new, $previous, $event->id, $timestamp, $event->body);
    });
});

it('marks a 2xx response succeeded and records the attempt', function () {
    $delivery = pendingDelivery(['custom_headers' => ['Authorization' => 'Bearer secret-token']]);
    Http::fake(['*' => Http::response('{"received": true}', 201, ['X-Request-Id' => 'abc'])]);

    DeliverWebhook::dispatchSync($delivery->id);

    $delivery->refresh();
    $attempt = onlyAttempt($delivery);

    expect($delivery->status)->toBe(DeliveryStatus::Succeeded)
        ->and($delivery->attempt_count)->toBe(1)
        ->and($delivery->last_status_code)->toBe(201)
        ->and($delivery->last_error)->toBeNull()
        ->and($delivery->delivered_at->equalTo(now()))->toBeTrue()
        ->and($attempt->attempt_number)->toBe(1)
        ->and($attempt->response_status)->toBe(201)
        ->and($attempt->response_headers['X-Request-Id'])->toBe(['abc'])
        ->and($attempt->response_body_snippet)->toBe('{"received": true}')
        ->and($attempt->duration_ms)->toBeInt()
        ->and($attempt->error)->toBeNull()
        ->and($attempt->request_headers['webhook-id'])->toBe($delivery->event_id)
        ->and($attempt->request_headers['Authorization'])->toBe('[redacted]');

    expect(DB::table('delivery_attempts')->whereRaw('request_headers::text like ?', ['%secret-token%'])->exists())->toBeFalse();
});

it('marks a non-2xx response failed', function (int $status) {
    $delivery = pendingDelivery();
    Http::fake(['*' => Http::response('nope', $status)]);

    DeliverWebhook::dispatchSync($delivery->id);

    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->last_status_code)->toBe($status)
        ->and($delivery->last_error)->toBe("The destination responded with HTTP {$status}.")
        ->and($delivery->delivered_at)->toBeNull()
        ->and(onlyAttempt($delivery)->response_status)->toBe($status);
})->with([400, 500, 503]);

it('does not follow redirects', function () {
    $delivery = pendingDelivery(['url' => 'https://receiver.test/hooks']);
    Http::fake([
        'receiver.test/hooks' => Http::response('', 302, ['Location' => 'https://elsewhere.test/']),
        'elsewhere.test/*' => Http::response(),
    ]);

    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertSentCount(1);
    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->fresh()->last_status_code)->toBe(302);
});

it('sends with the destination timeout', function () {
    $delivery = pendingDelivery(['timeout_seconds' => 3]);
    $timeout = null;
    Http::fake(function (Request $request, array $options) use (&$timeout) {
        $timeout = $options['timeout'];

        return Http::response();
    });

    DeliverWebhook::dispatchSync($delivery->id);

    expect($timeout)->toBeGreaterThan(2.9)->toBeLessThanOrEqual(3);
});

it('records a connection error as a failed attempt', function () {
    $delivery = pendingDelivery();
    Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

    DeliverWebhook::dispatchSync($delivery->id);

    $delivery->refresh();
    $attempt = onlyAttempt($delivery);

    expect($delivery->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->last_status_code)->toBeNull()
        ->and($delivery->last_error)->toContain('Operation timed out')
        ->and($attempt->response_status)->toBeNull()
        ->and($attempt->response_body_snippet)->toBeNull()
        ->and($attempt->error)->toContain('Operation timed out');
});

it('never sends to an address that now resolves to an internal one', function () {
    $delivery = pendingDelivery(['url' => 'https://rebound.test/hooks']);
    $this->fakeDns(['rebound.test' => ['10.0.0.5']]);
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Failed)
        ->and(onlyAttempt($delivery)->error)->toBe('This address is not allowed.');
});

it('keeps only the first 4 KB of the response body', function () {
    $delivery = pendingDelivery();
    Http::fake(['*' => Http::response(str_repeat('a', 4096).'TAIL', 500)]);

    DeliverWebhook::dispatchSync($delivery->id);

    expect(onlyAttempt($delivery)->response_body_snippet)->toBe(str_repeat('a', 4096));
});

it('stores a binary response body as text', function () {
    $delivery = pendingDelivery();
    Http::fake(['*' => Http::response("ok\x00\xff", 200, ['X-Odd' => "caf\xe9"])]);

    DeliverWebhook::dispatchSync($delivery->id);

    $attempt = onlyAttempt($delivery);

    expect($attempt->response_body_snippet)->toBe('ok?')
        ->and($attempt->response_headers['X-Odd'])->toBe(['caf?']);
});

it('sends nothing when another worker already has the delivery in flight', function () {
    $delivery = pendingDelivery();
    $delivery->update(['status' => DeliveryStatus::InFlight]);
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);
    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(DeliveryStatus::InFlight)
        ->and($delivery->attempts()->count())->toBe(0);
});

it('sends only once when the same job runs twice', function () {
    $delivery = pendingDelivery();
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);
    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertSentCount(1);
});

it('sends nothing for a finished delivery', function (DeliveryStatus $status) {
    $delivery = pendingDelivery();
    $delivery->update(['status' => $status]);
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe($status);
})->with([DeliveryStatus::Succeeded, DeliveryStatus::Failed, DeliveryStatus::Cancelled]);

it('sends a delivery whose retry is scheduled', function () {
    $delivery = pendingDelivery();
    $delivery->update(['status' => DeliveryStatus::RetryScheduled, 'attempt_count' => 2]);
    Http::fake();

    DeliverWebhook::dispatchSync($delivery->id);

    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::Succeeded)
        ->and($delivery->attempt_count)->toBe(3)
        ->and(onlyAttempt($delivery)->attempt_number)->toBe(3);
});
