<?php

use App\Http\Controllers\IngestController;
use Illuminate\Support\Facades\Route;

/*
 * Webhook ingest, outside the web middleware group: no session, cookies or CSRF.
 */
Route::match(['POST', 'PUT', 'PATCH'], 'in/{token}', IngestController::class)
    ->middleware('throttle:ingest')
    ->name('ingest');
