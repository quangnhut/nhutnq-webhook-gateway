<?php

use App\Actions\Replays\BulkReplayRejected;
use App\Actions\Replays\CancelBulkReplay;
use App\Actions\Replays\StartBulkReplay;
use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Jobs\ReplayDeliveriesChunk;
use App\Models\AuditLog;
use App\Models\BulkReplay;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->source = Source::factory()->create(['team_id' => $this->team->id]);
    $this->destination = Destination::factory()->create(['team_id' => $this->team->id]);
});

/**
 * Insert deliveries in bulk, each for its own event; factories would be too slow for thousands.
 *
 * @param  array<string, mixed>  $attributes
 * @return array<int, string> The delivery ids.
 */
function insertDeliveries(Source $source, Destination $destination, int $count, array $attributes = []): array
{
    $events = [];
    $deliveries = [];

    for ($i = 0; $i < $count; $i++) {
        $eventId = (string) Str::ulid();
        $events[] = [
            'id' => $eventId, 'team_id' => $source->team_id, 'source_id' => $source->id, 'idempotency_key' => $eventId,
            'method' => 'POST', 'headers' => '{}', 'content_type' => 'application/json', 'size_bytes' => 2, 'received_at' => now(),
        ];
        $deliveries[] = [
            'id' => (string) Str::ulid(), 'team_id' => $source->team_id, 'event_id' => $eventId, 'destination_id' => $destination->id,
            'status' => DeliveryStatus::Failed->value, 'attempt_count' => 7, 'created_at' => now(), 'updated_at' => now(), ...$attributes,
        ];
    }

    foreach (array_chunk($events, 500) as $chunk) {
        DB::table('events')->insert(array_map(fn (array $event) => $event + ['body' => DB::raw("decode('7b7d', 'hex')")], $chunk));
    }

    foreach (array_chunk($deliveries, 500) as $chunk) {
        DB::table('deliveries')->insert($chunk);
    }

    return array_column($deliveries, 'id');
}

/**
 * @param  array<string, mixed>  $filters
 */
function startBulkReplay(Team $team, User $user, array $filters = ['status' => 'failed']): BulkReplay
{
    return app(StartBulkReplay::class)->handle($team, $user, $filters);
}

it('replays 1,200 failed deliveries as 1,200 new deliveries in 3 batch jobs', function () {
    $originals = insertDeliveries($this->source, $this->destination, 1200);

    $bulkReplay = startBulkReplay($this->team, $this->owner);

    $replays = Delivery::query()->where('is_replay', true)->get();
    $bulkReplay->refresh();

    expect(DB::table('job_batches')->value('total_jobs'))->toBe(3)
        ->and($replays)->toHaveCount(1200)
        ->and($replays->pluck('replay_of_id')->sort()->values()->all())->toBe(collect($originals)->sort()->values()->all())
        ->and($replays->every(fn (Delivery $replay) => $replay->status === DeliveryStatus::Pending
            && $replay->replayed_by_user_id === $this->owner->id
            && $replay->team_id === $this->team->id))->toBeTrue()
        ->and(Delivery::query()->where('is_replay', false)->where('status', DeliveryStatus::Failed)->count())->toBe(1200)
        ->and($bulkReplay->total)->toBe(1200)
        ->and($bulkReplay->finished_at)->not->toBeNull()
        ->and($bulkReplay->progress())->toBe(100);
    Queue::assertPushedOn('replays', DeliverWebhook::class);
    Queue::assertPushed(DeliverWebhook::class, 1200);
});

it('skips deliveries whose payload has expired and replays the rest', function () {
    $payloads = emptyMongoPayloads();
    [$expired, $kept, $inPostgres] = insertDeliveries($this->source, $this->destination, 3);
    $expiredEvent = moveToMongo(Delivery::findOrFail($expired)->event);
    moveToMongo(Delivery::findOrFail($kept)->event);
    $payloads->deleteOne(['_id' => $expiredEvent->id]);

    $bulkReplay = startBulkReplay($this->team, $this->owner);

    expect(Delivery::query()->where('is_replay', true)->pluck('replay_of_id')->sort()->values()->all())
        ->toBe(collect([$kept, $inPostgres])->sort()->values()->all())
        ->and($bulkReplay->refresh()->finished_at)->not->toBeNull();
    Queue::assertPushed(DeliverWebhook::class, 2);
});

it('runs the chunks on the replays queue', function () {
    Queue::fake();
    insertDeliveries($this->source, $this->destination, 501);

    startBulkReplay($this->team, $this->owner);

    Queue::assertPushedOn('replays', ReplayDeliveriesChunk::class);
    expect(Queue::pushed(ReplayDeliveriesChunk::class)->map(fn (ReplayDeliveriesChunk $job) => count($job->deliveryIds))->all())->toBe([500, 1]);
});

it('records the start in the audit log', function () {
    insertDeliveries($this->source, $this->destination, 3);

    $bulkReplay = startBulkReplay($this->team, $this->owner, ['status' => 'failed', 'destination_id' => $this->destination->id]);

    expect(AuditLog::sole())
        ->action->toBe('bulk_replay.started')
        ->meta->toBe(['total' => 3, 'filters' => ['status' => 'failed', 'destination_id' => $this->destination->id]])
        ->and(AuditLog::sole()->subject->is($bulkReplay))->toBeTrue();
});

it('rejects a second bulk replay while one is running', function () {
    Queue::fake();
    insertDeliveries($this->source, $this->destination, 2);
    startBulkReplay($this->team, $this->owner);

    expect(fn () => startBulkReplay($this->team, $this->owner))
        ->toThrow(BulkReplayRejected::class, 'A bulk replay is already running for this team.');
    expect(BulkReplay::count())->toBe(1);
});

it('allows a bulk replay in another team while one is running', function () {
    Queue::fake();
    insertDeliveries($this->source, $this->destination, 1);
    startBulkReplay($this->team, $this->owner);

    $other = Team::factory()->create();
    insertDeliveries(Source::factory()->create(['team_id' => $other->id]), Destination::factory()->create(['team_id' => $other->id]), 1);

    expect(startBulkReplay($other, memberOf($other, TeamRole::Owner))->exists)->toBeTrue();
});

it('allows a new bulk replay once the last one finished', function () {
    insertDeliveries($this->source, $this->destination, 1);
    startBulkReplay($this->team, $this->owner);

    expect(startBulkReplay($this->team, $this->owner, ['status' => 'pending'])->exists)->toBeTrue();
});

it('rejects a bulk replay over the limit', function () {
    config(['gateway.bulk_replay_max_deliveries' => 5]);
    insertDeliveries($this->source, $this->destination, 6);

    expect(fn () => startBulkReplay($this->team, $this->owner))
        ->toThrow(BulkReplayRejected::class, 'More than 5 deliveries match these filters.');
    expect(BulkReplay::count())->toBe(0)
        ->and(Delivery::query()->where('is_replay', true)->count())->toBe(0);
});

it('rejects a bulk replay that matches nothing', function () {
    expect(fn () => startBulkReplay($this->team, $this->owner))->toThrow(BulkReplayRejected::class, 'No deliveries match these filters.');
});

it('never replays another team\'s deliveries', function () {
    $other = Team::factory()->create();
    insertDeliveries(Source::factory()->create(['team_id' => $other->id]), Destination::factory()->create(['team_id' => $other->id]), 3);

    expect(fn () => startBulkReplay($this->team, $this->owner, ['status' => 'failed', 'source_id' => Source::query()->where('team_id', $other->id)->value('id')]))
        ->toThrow(BulkReplayRejected::class);
    expect(Delivery::query()->where('is_replay', true)->count())->toBe(0);
});

it('leaves out deliveries that were already replayed', function () {
    insertDeliveries($this->source, $this->destination, 2);

    startBulkReplay($this->team, $this->owner, []);
    $second = startBulkReplay($this->team, $this->owner, []);

    expect($second->total)->toBe(2)
        ->and(Delivery::count())->toBe(6)
        ->and(Delivery::query()->whereNotNull('replay_of_id')->distinct()->count('replay_of_id'))->toBe(4);
});

it('selects deliveries by source, destination, status and date range', function () {
    $otherSource = Source::factory()->create(['team_id' => $this->team->id]);
    $otherDestination = Destination::factory()->create(['team_id' => $this->team->id]);
    $match = insertDeliveries($this->source, $this->destination, 1, ['created_at' => now()->subDays(2)]);
    insertDeliveries($otherSource, $this->destination, 1, ['created_at' => now()->subDays(2)]);
    insertDeliveries($this->source, $otherDestination, 1, ['created_at' => now()->subDays(2)]);
    insertDeliveries($this->source, $this->destination, 1, ['status' => 'succeeded', 'created_at' => now()->subDays(2)]);
    insertDeliveries($this->source, $this->destination, 1, ['created_at' => now()->subDays(5)]);
    insertDeliveries($this->source, $this->destination, 1);

    $ids = app(StartBulkReplay::class)->query($this->team, [
        'source_id' => $this->source->id,
        'destination_id' => $this->destination->id,
        'status' => 'failed',
        'from' => now()->subDays(3)->toDateString(),
        'to' => now()->subDays(2)->toDateString(),
    ])->pluck('id')->all();

    expect($ids)->toBe($match);
});

it('stops creating replays when cancelled', function () {
    Queue::fake();
    insertDeliveries($this->source, $this->destination, 3);
    $bulkReplay = startBulkReplay($this->team, $this->owner);

    app(CancelBulkReplay::class)->handle($bulkReplay, $this->owner);
    $job = Queue::pushed(ReplayDeliveriesChunk::class)->first()->withBatchId($bulkReplay->fresh()->batch_id);
    app()->call([$job, 'handle']);

    expect(Delivery::query()->where('is_replay', true)->count())->toBe(0)
        ->and($bulkReplay->fresh())
        ->cancelled_at->not->toBeNull()
        ->finished_at->not->toBeNull()
        ->and($bulkReplay->fresh()->batch()->cancelled())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'bulk_replay.cancelled')->count())->toBe(1);
});
