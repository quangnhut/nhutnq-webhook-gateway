<?php

use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->scopeBindings()
    ->group(function () {
        Route::view('dashboard', 'dashboard')->name('dashboard');

        Route::livewire('sources', 'pages::sources.index')->name('sources.index');
        Route::livewire('sources/create', 'pages::sources.create')->name('sources.create');
        Route::livewire('sources/{source}', 'pages::sources.show')->name('sources.show');
    });

require __DIR__.'/settings.php';
