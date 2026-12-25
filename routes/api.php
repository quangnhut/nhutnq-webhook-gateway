<?php

use App\Http\Controllers\Api\V1\SourceController;
use App\Http\Middleware\SetApiTeam;
use Illuminate\Support\Facades\Route;

/*
 * The public API. A token acts for its user in its team: every record is scoped to that team, and each route
 * needs the token ability named in its middleware as well as the user's team role.
 */
Route::prefix('v1')
    ->middleware(['auth:sanctum', SetApiTeam::class, 'throttle:api'])
    ->name('api.v1.')
    ->group(function () {
        Route::middleware('abilities:read')->group(function () {
            Route::get('sources', [SourceController::class, 'index'])->name('sources.index');
            Route::get('sources/{source}', [SourceController::class, 'show'])->name('sources.show');
        });
    });
