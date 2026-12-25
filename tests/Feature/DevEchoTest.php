<?php

use Carbon\CarbonInterval;
use Illuminate\Support\Sleep;

beforeEach(fn () => Sleep::fake());

it('answers with the given status and echoes the body', function (string $method, int $status) {
    $this->call($method, "/dev/echo/{$status}", [], [], [], [], '{"a": 1}')
        ->assertStatus($status)
        ->assertContent('{"a": 1}');

    Sleep::assertSequence([Sleep::for(0)->seconds()]);
})->with(['POST', 'PUT', 'PATCH'])->with([200, 410, 500, 503]);

it('waits for the requested delay, at most 60 seconds', function (string $sleep, int $seconds) {
    $this->post("/dev/echo/200?sleep={$sleep}")->assertOk();

    Sleep::assertSlept(fn (CarbonInterval $duration) => (int) $duration->totalSeconds === $seconds);
})->with([['5', 5], ['600', 60], ['-3', 0]]);

it('only accepts status codes from 200 to 599', function (string $status) {
    $this->post("/dev/echo/{$status}")->assertNotFound();
})->with(['100', '600', 'abc']);

it('is not available outside local and testing', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->post('/dev/echo/200')->assertNotFound();
});
