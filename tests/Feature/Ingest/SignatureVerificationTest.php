<?php

use App\Enums\SourceVerifier;
use App\Jobs\RouteEvent;
use App\Models\Event;
use App\Models\Source;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const SIGNED_BODY = "{\"type\": \"invoice.paid\",  \"amount\": 1.50}\n";
const SECRET = 'provider-shared-secret';

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
});

function sourceVerifiedBy(SourceVerifier $verifier): Source
{
    return Source::factory()->create(['verifier' => $verifier, 'verifier_secret' => SECRET]);
}

/**
 * @param  array<string, string>  $headers
 */
function expectRejected(Source $source, array $headers, string $body = SIGNED_BODY): void
{
    ingest($source->ingest_token, $body, $headers)->assertUnauthorized()->assertExactJson(['message' => 'Invalid signature.']);

    expect(Event::count())->toBe(0);
    Queue::assertNothingPushed();
}

test('hmac_sha256 accepts the hex hmac of the raw body in X-Signature', function () {
    $source = sourceVerifiedBy(SourceVerifier::HmacSha256);

    ingest($source->ingest_token, SIGNED_BODY, ['X-Signature' => hash_hmac('sha256', SIGNED_BODY, SECRET)])->assertStatus(202);
});

test('hmac_sha256 rejects a bad, missing or re-encoded signature', function () {
    $source = sourceVerifiedBy(SourceVerifier::HmacSha256);
    $reencoded = json_encode(json_decode(SIGNED_BODY));

    expectRejected($source, ['X-Signature' => hash_hmac('sha256', SIGNED_BODY, 'wrong-secret')]);
    expectRejected($source, []);
    expectRejected($source, ['X-Signature' => hash_hmac('sha256', $reencoded, SECRET)]);
});

test('github accepts sha256= plus the hex hmac in X-Hub-Signature-256', function () {
    $source = sourceVerifiedBy(SourceVerifier::Github);

    ingest($source->ingest_token, SIGNED_BODY, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', SIGNED_BODY, SECRET)])->assertStatus(202);
});

test('github rejects a bad or missing signature', function () {
    $source = sourceVerifiedBy(SourceVerifier::Github);

    expectRejected($source, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', SIGNED_BODY.' ', SECRET)]);
    expectRejected($source, ['X-Hub-Signature-256' => hash_hmac('sha256', SIGNED_BODY, SECRET)]);
    expectRejected($source, []);
});

test('stripe accepts a fresh timestamp signed with the body', function () {
    $source = sourceVerifiedBy(SourceVerifier::Stripe);
    $t = now()->getTimestamp();

    ingest($source->ingest_token, SIGNED_BODY, [
        'Stripe-Signature' => "t={$t},v1=".hash_hmac('sha256', "{$t}.".SIGNED_BODY, SECRET),
    ])->assertStatus(202);
});

test('stripe accepts any matching v1 signature, as during secret rotation', function () {
    $source = sourceVerifiedBy(SourceVerifier::Stripe);
    $t = now()->getTimestamp();
    $old = hash_hmac('sha256', "{$t}.".SIGNED_BODY, 'old-secret');
    $current = hash_hmac('sha256', "{$t}.".SIGNED_BODY, SECRET);

    ingest($source->ingest_token, SIGNED_BODY, ['Stripe-Signature' => "t={$t},v1={$old},v1={$current},v0=ignored"])->assertStatus(202);
});

test('stripe rejects a timestamp older than five minutes', function () {
    $source = sourceVerifiedBy(SourceVerifier::Stripe);
    $t = now()->subSeconds(301)->getTimestamp();

    expectRejected($source, ['Stripe-Signature' => "t={$t},v1=".hash_hmac('sha256', "{$t}.".SIGNED_BODY, SECRET)]);
});

test('stripe rejects a bad signature, a changed timestamp or a missing part', function () {
    $source = sourceVerifiedBy(SourceVerifier::Stripe);
    $t = now()->getTimestamp();
    $signature = hash_hmac('sha256', "{$t}.".SIGNED_BODY, SECRET);

    expectRejected($source, ['Stripe-Signature' => "t={$t},v1=".hash_hmac('sha256', "{$t}.".SIGNED_BODY, 'wrong')]);
    expectRejected($source, ['Stripe-Signature' => 't='.($t + 1).",v1={$signature}"]);
    expectRejected($source, ['Stripe-Signature' => "v1={$signature}"]);
    expectRejected($source, ['Stripe-Signature' => "t={$t}"]);
    expectRejected($source, []);
});

test('the signature is checked before anything is stored or queued', function () {
    $source = sourceVerifiedBy(SourceVerifier::HmacSha256);

    expectRejected($source, ['X-Signature' => 'not-a-signature']);
    Queue::assertNotPushed(RouteEvent::class);
});
