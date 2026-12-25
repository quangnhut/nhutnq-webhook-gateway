<?php

use App\Http\Controllers\Api\V1\BulkReplayController;
use App\Http\Controllers\Api\V1\ConnectionController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\DestinationController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\SourceController;
use App\Http\Middleware\SetApiTeam;
use Illuminate\Support\Facades\Route;

/*
 * The public API, described in docs/openapi.yaml. A token acts for its user in its team: every record is scoped
 * to that team, and each route needs the token ability named in its middleware as well as the user's team role.
 */
// Connection ids are integers: anything else is not found, rather than a database error.
Route::pattern('connection', '[0-9]+');

Route::prefix('v1')
    ->middleware(['auth:sanctum', SetApiTeam::class, 'throttle:api'])
    ->name('api.v1.')
    ->group(function () {
        Route::middleware('abilities:read')->group(function () {
            Route::get('sources', [SourceController::class, 'index'])->name('sources.index');
            Route::get('sources/{source}', [SourceController::class, 'show'])->name('sources.show');
            Route::get('destinations', [DestinationController::class, 'index'])->name('destinations.index');
            Route::get('destinations/{destination}', [DestinationController::class, 'show'])->name('destinations.show');
            Route::get('connections', [ConnectionController::class, 'index'])->name('connections.index');
            Route::get('connections/{connection}', [ConnectionController::class, 'show'])->name('connections.show');
            Route::get('events', [EventController::class, 'index'])->name('events.index');
            Route::get('events/{event}', [EventController::class, 'show'])->name('events.show');
            Route::get('deliveries', [DeliveryController::class, 'index'])->name('deliveries.index');
            Route::get('deliveries/{delivery}', [DeliveryController::class, 'show'])->name('deliveries.show');
            Route::get('bulk-replays/{bulkReplay}', [BulkReplayController::class, 'show'])->name('bulk-replays.show');
        });

        Route::middleware('abilities:write')->group(function () {
            Route::post('sources', [SourceController::class, 'store'])->name('sources.store');
            Route::patch('sources/{source}', [SourceController::class, 'update'])->name('sources.update');
            Route::delete('sources/{source}', [SourceController::class, 'destroy'])->name('sources.destroy');
            Route::post('destinations', [DestinationController::class, 'store'])->name('destinations.store');
            Route::patch('destinations/{destination}', [DestinationController::class, 'update'])->name('destinations.update');
            Route::delete('destinations/{destination}', [DestinationController::class, 'destroy'])->name('destinations.destroy');
            Route::post('connections', [ConnectionController::class, 'store'])->name('connections.store');
            Route::patch('connections/{connection}', [ConnectionController::class, 'update'])->name('connections.update');
            Route::delete('connections/{connection}', [ConnectionController::class, 'destroy'])->name('connections.destroy');
            Route::post('deliveries/{delivery}/cancel', [DeliveryController::class, 'cancel'])->name('deliveries.cancel');
        });

        Route::middleware('abilities:replay')->group(function () {
            Route::post('deliveries/{delivery}/replay', [DeliveryController::class, 'replay'])->name('deliveries.replay');
            Route::post('bulk-replays', [BulkReplayController::class, 'store'])->name('bulk-replays.store');
            Route::post('bulk-replays/{bulkReplay}/cancel', [BulkReplayController::class, 'cancel'])->name('bulk-replays.cancel');
        });
    });
