<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;

/*
 * A destination for testing deliveries by hand: it answers with the given status after
 * ?sleep= seconds (at most 60), and echoes the request body. Outside local it is a 404.
 */
Route::any('dev/echo/{status}', function (Request $request, int $status) {
    abort_unless(app()->environment('local', 'testing'), 404);

    Sleep::for(min(max($request->integer('sleep'), 0), 60))->seconds();

    return response($request->getContent(), $status);
})->where('status', '[2-5][0-9][0-9]')->name('dev.echo');
