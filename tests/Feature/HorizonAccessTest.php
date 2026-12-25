<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('guests cannot open horizon', function () {
    $this->get('/horizon')->assertForbidden();
});

test('users not on the horizon list cannot open horizon', function () {
    $this->actingAs(User::factory()->create())
        ->get('/horizon')
        ->assertForbidden();
});

test('people in the admin emails can open horizon', function () {
    config(['gateway.admin_emails' => ['ops@example.com']]);

    $this->actingAs(User::factory()->create(['email' => 'ops@example.com']))
        ->get('/horizon')
        ->assertOk();
});
