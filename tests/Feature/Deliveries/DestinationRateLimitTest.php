<?php

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Delivery;
use App\Models\Destination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    Queue::fake([DeliverWebhook::class]);
    $this->freezeSecond();
});

/**
 * @return array<int, Delivery>
 */
function deliveriesTo(Destination $destination, int $count): array
{
    return Delivery::factory()->count($count)->create([
        'team_id' => $destination->team_id,
        'destination_id' => $destination->id,
    ])->all();
}

it('holds back deliveries over the destination rate limit without counting an attempt', function () {
    $destination = Destination::factory()->create(['rate_limit_per_second' => 2]);
    [$first, $second, $third] = deliveriesTo($destination, 3);

    deliverNow($first->id);
    deliverNow($second->id);
    deliverNow($third->id);

    Http::assertSentCount(2);
    $third->refresh();

    expect($third->status)->toBe(DeliveryStatus::Pending)
        ->and($third->attempt_count)->toBe(0)
        ->and($third->attempts()->count())->toBe(0);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $third->id
        && $job->delay->between(now()->addSecond(), now()->addSeconds(2)));
});

it('sends the held-back delivery in the next second', function () {
    $destination = Destination::factory()->create(['rate_limit_per_second' => 1]);
    [$first, $second] = deliveriesTo($destination, 2);

    deliverNow($first->id);
    deliverNow($second->id);
    $this->travel(1)->second();
    deliverNow($second->id);

    Http::assertSentCount(2);
    expect($second->fresh()->status)->toBe(DeliveryStatus::Succeeded);
});

it('counts each destination separately', function () {
    $limited = Destination::factory()->create(['rate_limit_per_second' => 1]);
    $other = Destination::factory()->create(['rate_limit_per_second' => 1]);

    deliverNow(deliveriesTo($limited, 1)[0]->id);
    deliverNow(deliveriesTo($other, 1)[0]->id);

    Http::assertSentCount(2);
});

it('does not limit a destination without a rate limit', function () {
    $destination = Destination::factory()->create(['rate_limit_per_second' => null]);

    foreach (deliveriesTo($destination, 5) as $delivery) {
        deliverNow($delivery->id);
    }

    Http::assertSentCount(5);
    Queue::assertNothingPushed();
});

it('does not use up the limit on a delivery that is already finished', function () {
    $destination = Destination::factory()->create(['rate_limit_per_second' => 1]);
    [$done, $next] = deliveriesTo($destination, 2);
    $done->update(['status' => DeliveryStatus::Succeeded]);

    deliverNow($done->id);
    deliverNow($next->id);

    Http::assertSentCount(1);
    expect($next->fresh()->status)->toBe(DeliveryStatus::Succeeded);
});
