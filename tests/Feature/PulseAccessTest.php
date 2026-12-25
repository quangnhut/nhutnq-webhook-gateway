<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['gateway.admin_emails' => ['ops@example.com']]);
});

test('only people in the admin emails may view pulse', function () {
    expect(Gate::forUser(User::factory()->create(['email' => 'ops@example.com']))->allows('viewPulse'))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->allows('viewPulse'))->toBeFalse()
        ->and(Gate::allows('viewPulse'))->toBeFalse();
});

test('everyone may view pulse in local', function () {
    app()->detectEnvironment(fn () => 'local');

    expect(Gate::forUser(User::factory()->create())->allows('viewPulse'))->toBeTrue();
});
