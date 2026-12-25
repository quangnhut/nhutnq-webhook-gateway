<?php

use App\Enums\ApiAbility;
use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\BulkReplay;
use App\Models\Delivery;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    $this->team = Team::factory()->create();
    $this->token = apiToken($this->team);
});

/**
 * A bulk replay of the team that is still running.
 */
function runningBulkReplay(Team $team): BulkReplay
{
    $bulkReplay = new BulkReplay(['filters' => ['status' => 'failed'], 'total' => 10]);
    $bulkReplay->team_id = $team->id;
    $bulkReplay->save();

    return $bulkReplay;
}

test('a bulk replay replays the matching deliveries and reports its progress', function () {
    $failed = Delivery::factory()->count(2)->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Failed]);
    Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Succeeded]);
    Delivery::factory()->create(['status' => DeliveryStatus::Failed]);

    $response = withApiToken($this->token)->postJson('/api/v1/bulk-replays', ['status' => 'failed'])
        ->assertAccepted()
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.filters', ['status' => 'failed']);

    withApiToken($this->token)->getJson('/api/v1/bulk-replays/'.$response->json('data.id'))
        ->assertOk()
        ->assertJsonPath('data.status', 'finished')
        ->assertJsonPath('data.progress', 100);

    foreach ($failed as $delivery) {
        expect($delivery->replays()->count())->toBe(1);
    }
});

test('a bulk replay that matches nothing, or while another runs, is rejected', function () {
    withApiToken($this->token)->postJson('/api/v1/bulk-replays', ['status' => 'failed'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'No deliveries match these filters.']);

    Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Failed]);
    runningBulkReplay($this->team);

    withApiToken($this->token)->postJson('/api/v1/bulk-replays', ['status' => 'failed'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A bulk replay is already running for this team. Wait for it to finish or cancel it.');
});

test('invalid filters are rejected', function () {
    withApiToken($this->token)->postJson('/api/v1/bulk-replays', ['status' => 'lost', 'to' => '25/12/2026'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'to']);
});

test('a running bulk replay can be cancelled once', function () {
    $bulkReplay = runningBulkReplay($this->team);

    withApiToken($this->token)->getJson('/api/v1/bulk-replays/'.$bulkReplay->id)->assertJsonPath('data.status', 'running');

    withApiToken($this->token)->postJson('/api/v1/bulk-replays/'.$bulkReplay->id.'/cancel')
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    withApiToken($this->token)->postJson('/api/v1/bulk-replays/'.$bulkReplay->id.'/cancel')->assertConflict();
});

test('a token without the replay ability, or a member\'s token, cannot start or cancel a bulk replay', function () {
    Delivery::factory()->create(['team_id' => $this->team->id, 'status' => DeliveryStatus::Failed]);
    $bulkReplay = runningBulkReplay($this->team);

    foreach ([apiToken($this->team, abilities: [ApiAbility::Read, ApiAbility::Write]), apiToken($this->team, TeamRole::Member)] as $token) {
        withApiToken($token)->postJson('/api/v1/bulk-replays', ['status' => 'failed'])->assertForbidden();
        withApiToken($token)->postJson('/api/v1/bulk-replays/'.$bulkReplay->id.'/cancel')->assertForbidden();
    }

    withApiToken(apiToken($this->team, TeamRole::Member, [ApiAbility::Read]))
        ->getJson('/api/v1/bulk-replays/'.$bulkReplay->id)
        ->assertOk();

    expect($bulkReplay->fresh()->finished_at)->toBeNull();
});

test('another team\'s bulk replay cannot be read or cancelled', function () {
    $other = runningBulkReplay(Team::factory()->create());

    withApiToken($this->token)->getJson('/api/v1/bulk-replays/'.$other->id)->assertNotFound();
    withApiToken($this->token)->postJson('/api/v1/bulk-replays/'.$other->id.'/cancel')->assertNotFound();

    expect($other->fresh()->finished_at)->toBeNull();
});
