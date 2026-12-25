<?php

use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->scopeBindings()
    ->group(function () {
        Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

        Route::livewire('sources', 'pages::sources.index')->name('sources.index');
        Route::livewire('sources/create', 'pages::sources.create')->name('sources.create');
        Route::livewire('sources/{source}', 'pages::sources.show')->name('sources.show');

        Route::livewire('destinations', 'pages::destinations.index')->name('destinations.index');
        Route::livewire('destinations/create', 'pages::destinations.create')->name('destinations.create');
        Route::livewire('destinations/{destination}', 'pages::destinations.show')->name('destinations.show');

        Route::livewire('connections', 'pages::connections.index')->name('connections.index');

        Route::livewire('events', 'pages::events.index')->name('events.index');
        Route::livewire('events/{event}', 'pages::events.show')->name('events.show');

        Route::livewire('deliveries', 'pages::deliveries.index')->name('deliveries.index');

        Route::livewire('api-tokens', 'pages::api-tokens.index')->name('api-tokens.index');
    });

require __DIR__.'/settings.php';
