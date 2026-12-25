<?php

use App\Enums\TeamRole;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function memberOf(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user;
}

dataset('managed resources', [
    'source' => Source::class,
    'destination' => Destination::class,
    'connection' => Connection::class,
]);

dataset('read-only resources', [
    'event' => Event::class,
    'delivery' => Delivery::class,
]);

test('admins and owners can manage their team\'s resources', function (string $model) {
    $record = $model::factory()->create();

    foreach ([TeamRole::Owner, TeamRole::Admin] as $role) {
        $user = memberOf($record->team, $role);

        expect($user->can('viewAny', [$model, $record->team]))->toBeTrue()
            ->and($user->can('view', $record))->toBeTrue()
            ->and($user->can('create', [$model, $record->team]))->toBeTrue()
            ->and($user->can('update', $record))->toBeTrue()
            ->and($user->can('delete', $record))->toBeTrue();
    }
})->with('managed resources');

test('members can view but not change their team\'s resources', function (string $model) {
    $record = $model::factory()->create();
    $user = memberOf($record->team, TeamRole::Member);

    expect($user->can('viewAny', [$model, $record->team]))->toBeTrue()
        ->and($user->can('view', $record))->toBeTrue()
        ->and($user->can('create', [$model, $record->team]))->toBeFalse()
        ->and($user->can('update', $record))->toBeFalse()
        ->and($user->can('delete', $record))->toBeFalse();
})->with('managed resources');

test('another team\'s owner cannot see or change the resources', function (string $model) {
    $record = $model::factory()->create();
    $outsider = memberOf(Team::factory()->create(), TeamRole::Owner);

    expect($outsider->can('viewAny', [$model, $record->team]))->toBeFalse()
        ->and($outsider->can('view', $record))->toBeFalse()
        ->and($outsider->can('create', [$model, $record->team]))->toBeFalse()
        ->and($outsider->can('update', $record))->toBeFalse()
        ->and($outsider->can('delete', $record))->toBeFalse();
})->with('managed resources');

test('members can view their team\'s events and deliveries, outsiders cannot', function (string $model) {
    $record = $model::factory()->create();
    $member = memberOf($record->team, TeamRole::Member);
    $outsider = memberOf(Team::factory()->create(), TeamRole::Owner);

    expect($member->can('viewAny', [$model, $record->team]))->toBeTrue()
        ->and($member->can('view', $record))->toBeTrue()
        ->and($outsider->can('viewAny', [$model, $record->team]))->toBeFalse()
        ->and($outsider->can('view', $record))->toBeFalse();
})->with('read-only resources');
