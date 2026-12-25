<?php

use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Event;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('deleting a source or destination deletes its connections', function () {
    $first = Connection::factory()->create();
    $second = Connection::factory()->create();

    $first->source->delete();
    $second->destination->delete();

    expect(Connection::count())->toBe(0);
});

test('a source with events cannot be deleted', function () {
    $event = Event::factory()->create();

    expect(fn () => $event->source->delete())->toThrow(QueryException::class);
});

test('a destination with deliveries cannot be deleted', function () {
    $delivery = Delivery::factory()->create();

    expect(fn () => $delivery->destination->delete())->toThrow(QueryException::class);
});
