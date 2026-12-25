<?php

use App\Enums\ApiAbility;
use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    $this->team = Team::factory()->create();
    $this->token = apiToken($this->team);
    $this->delivery = Delivery::factory()->create([
        'team_id' => $this->team->id,
        'status' => DeliveryStatus::Failed,
        'attempt_count' => 1,
    ]);
    $this->otherDelivery = Delivery::factory()->create(['status' => DeliveryStatus::Pending]);
});

test('deliveries are listed and filtered, only the team\'s', function () {
    $succeeded = Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Succeeded]);

    withApiToken($this->token)->getJson('/api/v1/deliveries')->assertOk()->assertJsonCount(2, 'data');
    withApiToken($this->token)->getJson('/api/v1/deliveries?status=failed')->assertJsonPath('data.*.id', [$this->delivery->id]);
    withApiToken($this->token)->getJson('/api/v1/deliveries?destination_id='.$succeeded->destination_id)->assertJsonPath('data.*.id', [$succeeded->id]);
    withApiToken($this->token)->getJson('/api/v1/deliveries?status=lost')->assertUnprocessable()->assertJsonValidationErrors(['status']);
});

test('a delivery is shown with its attempts, with custom header values redacted', function () {
    DeliveryAttempt::factory()->for($this->delivery)->create([
        'response_status' => 500,
        'request_headers' => ['Authorization' => '[redacted]', 'webhook-id' => $this->delivery->event_id],
    ]);

    withApiToken($this->token)->getJson('/api/v1/deliveries/'.$this->delivery->id)
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.attempts.0.response_status', 500)
        ->assertJsonPath('data.attempts.0.request_headers.Authorization', '[redacted]');
});

test('a delivery can be replayed to its destination', function () {
    $response = withApiToken($this->token)->postJson('/api/v1/deliveries/'.$this->delivery->id.'/replay')
        ->assertAccepted()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.is_replay', true)
        ->assertJsonPath('data.replay_of_id', $this->delivery->id);

    $replay = Delivery::query()->findOrFail($response->json('data.id'));
    expect($replay->destination_id)->toBe($this->delivery->destination_id)
        ->and(AuditLog::query()->where('action', 'delivery.replayed')->exists())->toBeTrue();
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $replay->id);
});

test('a delivery whose payload has expired cannot be replayed', function () {
    emptyMongoPayloads();
    moveToMongo($this->delivery->event);
    emptyMongoPayloads();

    withApiToken($this->token)->postJson('/api/v1/deliveries/'.$this->delivery->id.'/replay')
        ->assertConflict()
        ->assertExactJson(['message' => "This event's payload has expired, so it cannot be sent again."]);

    expect(Delivery::query()->where('is_replay', true)->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a delivery\'s event can be replayed to another destination of the team, not another team\'s', function () {
    $other = Destination::factory()->for($this->team)->create();

    withApiToken($this->token)->postJson('/api/v1/deliveries/'.$this->delivery->id.'/replay', ['destination_id' => $other->id])
        ->assertAccepted()
        ->assertJsonPath('data.destination_id', $other->id)
        ->assertJsonPath('data.replay_of_id', null);

    withApiToken($this->token)->postJson('/api/v1/deliveries/'.$this->delivery->id.'/replay', ['destination_id' => $this->otherDelivery->destination_id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['destination_id']);
});

test('a token without the replay ability cannot replay', function () {
    withApiToken(apiToken($this->team, abilities: [ApiAbility::Read, ApiAbility::Write]))
        ->postJson('/api/v1/deliveries/'.$this->delivery->id.'/replay')
        ->assertForbidden();

    expect($this->delivery->replays()->count())->toBe(0);
});

test('a member\'s token cannot replay, even with the replay ability', function () {
    withApiToken(apiToken($this->team, TeamRole::Member))
        ->postJson('/api/v1/deliveries/'.$this->delivery->id.'/replay')
        ->assertForbidden();
});

test('a waiting delivery can be cancelled, a finished one cannot', function () {
    $waiting = Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::RetryScheduled]);

    withApiToken($this->token)->postJson('/api/v1/deliveries/'.$waiting->id.'/cancel')
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    withApiToken($this->token)->postJson('/api/v1/deliveries/'.$this->delivery->id.'/cancel')
        ->assertConflict()
        ->assertJsonStructure(['message']);
});

test('a read-only token cannot cancel', function () {
    $waiting = Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Pending]);

    withApiToken(apiToken($this->team, abilities: [ApiAbility::Read, ApiAbility::Replay]))
        ->postJson('/api/v1/deliveries/'.$waiting->id.'/cancel')
        ->assertForbidden();

    expect($waiting->fresh()->status)->toBe(DeliveryStatus::Pending);
});

test('another team\'s delivery cannot be read, replayed or cancelled', function () {
    $id = $this->otherDelivery->id;

    withApiToken($this->token)->getJson("/api/v1/deliveries/{$id}")->assertNotFound();
    withApiToken($this->token)->postJson("/api/v1/deliveries/{$id}/replay")->assertNotFound();
    withApiToken($this->token)->postJson("/api/v1/deliveries/{$id}/cancel")->assertNotFound();

    expect($this->otherDelivery->fresh()->status)->toBe(DeliveryStatus::Pending)
        ->and($this->otherDelivery->replays()->count())->toBe(0);
});
