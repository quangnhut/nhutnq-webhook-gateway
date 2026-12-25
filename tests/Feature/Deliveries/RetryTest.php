<?php

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake([DeliverWebhook::class]);
    $this->freezeSecond();
});

/**
 * Run the delivery job as the queue would when the scheduled retry comes due.
 */
function runRetry(Delivery $delivery): Delivery
{
    test()->travelTo($delivery->next_attempt_at);
    deliverNow($delivery->id);

    return $delivery->fresh();
}

function delayOf(Delivery $delivery): int
{
    return (int) now()->diffInSeconds($delivery->next_attempt_at);
}

it('retries until the destination succeeds', function () {
    Http::fakeSequence()->push('', 500)->push('', 500)->push('ok', 200);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);
    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::RetryScheduled)
        ->and($delivery->attempt_count)->toBe(1);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $delivery->id
        && $job->delay->equalTo($delivery->next_attempt_at));

    $delivery = runRetry($delivery);
    expect($delivery->status)->toBe(DeliveryStatus::RetryScheduled);

    $delivery = runRetry($delivery);

    expect($delivery->status)->toBe(DeliveryStatus::Succeeded)
        ->and($delivery->attempt_count)->toBe(3)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->attempts()->pluck('response_status')->all())->toBe([500, 500, 200]);
    Queue::assertPushed(DeliverWebhook::class, 2);
});

it('retries timeouts, 408, 429 and server errors', function (int $status) {
    Http::fake(['*' => Http::response('', $status)]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::RetryScheduled);
})->with([408, 429, 500, 502, 503, 504]);

it('fails a 400 after one attempt', function () {
    Http::fake(['*' => Http::response('', 400)]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);
    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->attempt_count)->toBe(1)
        ->and($delivery->next_attempt_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('waits as long as Retry-After asks when that is longer than the schedule', function (int $status, string $retryAfter, int $expected) {
    Http::fake(['*' => Http::response('', $status, ['Retry-After' => $retryAfter])]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);

    expect(delayOf($delivery->fresh()))->toBe($expected);
})->with([
    '429 in seconds' => [429, '120', 120],
    '503 in seconds' => [503, '300', 300],
    '503 as a date' => [503, fn () => now()->addSeconds(600)->toRfc7231String(), 600],
    'capped at 24 hours' => [429, '999999', 86_400],
]);

it('keeps the scheduled delay when Retry-After is shorter or unreadable', function (int $status, string $retryAfter) {
    Http::fake(['*' => Http::response('', $status, ['Retry-After' => $retryAfter])]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);

    expect(delayOf($delivery->fresh()))->toBeBetween(24, 36);
})->with([
    'shorter' => [429, '5'],
    'unreadable' => [429, 'soon'],
    'on a 500' => [500, '120'],
]);

it('fails after the destination max attempts', function () {
    Http::fake(['*' => Http::response('', 500)]);
    $delivery = Delivery::factory()->create();
    $delivery->destination->update(['max_attempts' => 3]);

    deliverNow($delivery->id);
    $delivery = runRetry($delivery->fresh());
    $delivery = runRetry($delivery);

    expect($delivery->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->attempt_count)->toBe(3)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->last_error)->toBe('The destination responded with HTTP 500.');
    Http::assertSentCount(3);
    Queue::assertPushed(DeliverWebhook::class, 2);
});

it('waits longer before each retry, within 20 % of the schedule', function () {
    Http::fake(['*' => Http::response('', 503)]);
    $delivery = Delivery::factory()->create();
    $delivery->destination->update(['max_attempts' => 7]);

    deliverNow($delivery->id);
    $delivery->refresh();
    $delays = [delayOf($delivery)];

    for ($retry = 1; $retry < 6; $retry++) {
        $delivery = runRetry($delivery);
        $delays[] = delayOf($delivery);
    }

    foreach ([30, 120, 600, 3600, 21600, 86400] as $index => $scheduled) {
        expect($delays[$index])->toBeBetween((int) floor($scheduled * 0.8), (int) ceil($scheduled * 1.2));
    }

    expect($delays)->toBe(collect($delays)->sort()->values()->all())
        ->and(runRetry($delivery)->status)->toBe(DeliveryStatus::Failed);
});

it('spreads retries out instead of sending them all at the same moment', function () {
    Http::fake(['*' => Http::response('', 500)]);
    $deliveries = Delivery::factory()->count(10)->create();

    foreach ($deliveries as $delivery) {
        deliverNow($delivery->id);
    }

    expect($deliveries->map(fn (Delivery $delivery) => delayOf($delivery->fresh()))->unique()->count())->toBeGreaterThan(1);
});
