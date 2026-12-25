<?php

use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Connection;

test('the mongodb connection reaches the test database', function () {
    $connection = DB::connection('mongodb');

    expect($connection)->toBeInstanceOf(Connection::class)
        ->and($connection->getDatabaseName())->toBe('testing')
        ->and($connection->getDatabase()->command(['ping' => 1])->toArray()[0]['ok'])->toEqual(1);
});
