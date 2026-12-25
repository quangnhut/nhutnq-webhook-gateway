<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

test('up is 200 when the database, redis and the queues are fine', function () {
    $this->getJson('/up')
        ->assertOk()
        ->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok', 'queue' => 'ok']])
        ->assertCookieMissing(config('session.cookie'));
});

test('up checks mongodb when it holds the payloads', function () {
    config(['gateway.payload_store' => 'mongo']);

    $this->getJson('/up')->assertOk()->assertJsonPath('checks.mongodb', 'ok');
});

test('up is 503 when the database cannot be reached, without saying why', function () {
    Exceptions::fake();
    config([
        'database.connections.unreachable' => [...config('database.connections.pgsql'), 'host' => '127.0.0.1', 'port' => 1],
        'database.default' => 'unreachable',
    ]);

    $this->getJson('/up')
        ->assertServiceUnavailable()
        ->assertExactJson(['status' => 'failing', 'checks' => ['database' => 'failing', 'redis' => 'ok', 'queue' => 'ok']]);
    Exceptions::assertReported(QueryException::class);
});

test('up is 503 when redis cannot be reached', function () {
    Exceptions::fake();
    Redis::shouldReceive('connection->ping')->andThrow(new RedisException('Connection refused'));

    $this->getJson('/up')
        ->assertServiceUnavailable()
        ->assertJsonPath('checks.redis', 'failing')
        ->assertDontSee('Connection refused');
});

test('up is 503 when more jobs are waiting than the backlog allows', function () {
    config(['gateway.health_max_queue_backlog' => 10]);
    Queue::shouldReceive('pendingSize')->with('deliveries')->andReturn(11);
    Queue::shouldReceive('pendingSize')->andReturn(0);

    $this->getJson('/up')
        ->assertServiceUnavailable()
        ->assertJsonPath('checks.queue', 'failing')
        ->assertJsonPath('checks.database', 'ok');
});

test('jobs up to the backlog limit are fine', function () {
    config(['gateway.health_max_queue_backlog' => 10]);
    Queue::shouldReceive('pendingSize')->with('deliveries')->andReturn(10);
    Queue::shouldReceive('pendingSize')->andReturn(0);

    $this->getJson('/up')->assertOk();
});
