<?php

use App\Actions\Deliveries\CancelDeliveries;
use App\Enums\DeliveryStatus;
use App\Enums\TeamRole;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
});

function deliveryWithStatus(Team $team, DeliveryStatus $status): Delivery
{
    return Delivery::factory()->create(['team_id' => $team->id, 'status' => $status, 'next_attempt_at' => now()->addMinute()]);
}

it('cancels only deliveries that are waiting to be sent', function () {
    $deliveries = collect(DeliveryStatus::cases())->mapWithKeys(fn (DeliveryStatus $status) => [$status->value => deliveryWithStatus($this->team, $status)]);

    $count = app(CancelDeliveries::class)->handle($this->team, $this->owner, $deliveries->pluck('id')->all());

    expect($count)->toBe(2)
        ->and($deliveries->map(fn (Delivery $delivery) => $delivery->fresh()->status->value)->all())->toBe([
            'pending' => 'cancelled',
            'in_flight' => 'in_flight',
            'succeeded' => 'succeeded',
            'retry_scheduled' => 'cancelled',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
        ])
        ->and($deliveries['retry_scheduled']->fresh()->next_attempt_at)->toBeNull();
});

it('records one audit entry with the cancelled deliveries', function () {
    $pending = deliveryWithStatus($this->team, DeliveryStatus::Pending);
    $done = deliveryWithStatus($this->team, DeliveryStatus::Succeeded);

    app(CancelDeliveries::class)->handle($this->team, $this->owner, [$pending->id, $done->id]);
    app(CancelDeliveries::class)->handle($this->team, $this->owner, [$done->id]);

    expect(AuditLog::sole())
        ->action->toBe('deliveries.cancelled')
        ->team_id->toBe($this->team->id)
        ->user_id->toBe($this->owner->id)
        ->meta->toBe(['delivery_ids' => [$pending->id]]);
});

it('never cancels another team\'s deliveries', function () {
    $foreign = deliveryWithStatus(Team::factory()->create(), DeliveryStatus::Pending);

    expect(app(CancelDeliveries::class)->handle($this->team, $this->owner, [$foreign->id]))->toBe(0)
        ->and($foreign->fresh()->status)->toBe(DeliveryStatus::Pending);
});

it('never sends a cancelled delivery', function () {
    Http::preventStrayRequests();
    Http::fake();
    $delivery = deliveryWithStatus($this->team, DeliveryStatus::RetryScheduled);

    app(CancelDeliveries::class)->handle($this->team, $this->owner, [$delivery->id]);
    deliverNow($delivery->id);

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Cancelled);
});

it('lets only owners and admins cancel', function (TeamRole $role, bool $allowed) {
    expect(Gate::forUser(memberOf($this->team, $role))->allows('manage', [Delivery::class, $this->team]))->toBe($allowed)
        ->and(Gate::forUser(memberOf(Team::factory()->create(), TeamRole::Owner))->allows('manage', [Delivery::class, $this->team]))->toBeFalse();
})->with([[TeamRole::Owner, true], [TeamRole::Admin, true], [TeamRole::Member, false]]);
