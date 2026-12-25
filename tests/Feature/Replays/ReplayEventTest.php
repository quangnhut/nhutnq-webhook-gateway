<?php

use App\Actions\Replays\PayloadExpired;
use App\Actions\Replays\ReplayEvent;
use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Team;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->original = Delivery::factory()->create([
        'team_id' => $this->team->id,
        'status' => DeliveryStatus::Failed,
        'attempt_count' => 7,
        'last_status_code' => 500,
    ]);
});

function replay(Delivery $delivery, $user): Delivery
{
    return app(ReplayEvent::class)->handle($delivery->event, $delivery->destination, $user, replayOf: $delivery);
}

it('creates a new delivery and leaves the original untouched', function () {
    $before = $this->original->fresh()->getAttributes();
    $this->travel(1)->minute();

    $replay = replay($this->original, $this->owner);

    expect($this->original->fresh()->getAttributes())->toBe($before)
        ->and($replay->id)->not->toBe($this->original->id)
        ->and($replay->fresh())
        ->event_id->toBe($this->original->event_id)
        ->destination_id->toBe($this->original->destination_id)
        ->team_id->toBe($this->team->id)
        ->status->toBe(DeliveryStatus::Pending)
        ->attempt_count->toBe(0)
        ->replay_of_id->toBe($this->original->id)
        ->replayed_by_user_id->toBe($this->owner->id)
        ->is_replay->toBeTrue();
    Queue::assertPushedOn('replays', DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $replay->id);
});

it('replays an event whose payload is in mongodb', function () {
    emptyMongoPayloads();
    moveToMongo($this->original->event);

    expect(replay($this->original, $this->owner)->is_replay)->toBeTrue();
});

it('refuses to replay an event whose payload has expired, and records nothing', function () {
    emptyMongoPayloads();
    moveToMongo($this->original->event);
    emptyMongoPayloads();

    expect(fn () => replay($this->original, $this->owner))
        ->toThrow(PayloadExpired::class, "This event's payload has expired, so it cannot be sent again.")
        ->and(Delivery::query()->where('is_replay', true)->count())->toBe(0)
        ->and(AuditLog::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('records the replay in the audit log', function () {
    $replay = replay($this->original, $this->owner);

    expect(AuditLog::sole())
        ->action->toBe('delivery.replayed')
        ->user_id->toBe($this->owner->id)
        ->team_id->toBe($this->team->id)
        ->meta->toBe(['replay_id' => $replay->id])
        ->and(AuditLog::sole()->subject->is($this->original))->toBeTrue();
});

it('sends the replay with the same webhook-id as the original, so receivers can dedupe', function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->original->update(['status' => DeliveryStatus::Pending, 'attempt_count' => 0]);

    deliverNow($this->original->id);
    deliverNow(replay($this->original, $this->owner)->id);

    $ids = Http::recorded()->map(fn (array $pair) => $pair[0]->header('webhook-id')[0]);

    expect($ids->all())->toBe([$this->original->event_id, $this->original->event_id]);
    Http::assertSent(fn (Request $request) => $request->body() === $this->original->event->body);
});

it('can replay the same delivery more than once', function () {
    replay($this->original, $this->owner);
    replay($this->original, $this->owner);

    expect($this->original->replays()->count())->toBe(2);
});

it('replays an event to another destination of the team', function () {
    $other = Destination::factory()->create(['team_id' => $this->team->id]);
    $event = $this->original->event;

    $replay = app(ReplayEvent::class)->handle($event, $other, $this->owner);
    $again = app(ReplayEvent::class)->handle($event, $other, $this->owner);

    expect($replay->fresh())
        ->destination_id->toBe($other->id)
        ->event_id->toBe($event->id)
        ->replay_of_id->toBeNull()
        ->is_replay->toBeTrue()
        ->and($again->id)->not->toBe($replay->id)
        ->and(AuditLog::query()->where('action', 'event.replayed')->count())->toBe(2);
});

it('replays an event to the destination it was already delivered to', function () {
    $replay = app(ReplayEvent::class)->handle($this->original->event, $this->original->destination, $this->owner);

    expect($replay->exists)->toBeTrue();
});

it('never replays an event to a destination of another team', function () {
    $foreign = Destination::factory()->create();

    expect(fn () => app(ReplayEvent::class)->handle($this->original->event, $foreign, $this->owner))
        ->toThrow(InvalidArgumentException::class);
    expect(Delivery::count())->toBe(1);
    Queue::assertNothingPushed();
});

it('lets only owners and admins of the team replay', function (TeamRole $role, bool $allowed) {
    $user = memberOf($this->team, $role);

    expect(Gate::forUser($user)->allows('replay', $this->original))->toBe($allowed)
        ->and(Gate::forUser($user)->allows('replay', $this->original->event))->toBe($allowed);
})->with([[TeamRole::Owner, true], [TeamRole::Admin, true], [TeamRole::Member, false]]);

it('forbids a user of another team from replaying the delivery', function () {
    $outsider = memberOf(Team::factory()->create(), TeamRole::Owner);

    expect(fn () => Gate::forUser($outsider)->authorize('replay', $this->original))
        ->toThrow(AuthorizationException::class);
    expect(Gate::forUser($outsider)->allows('replay', $this->original->event))->toBeFalse();
});
