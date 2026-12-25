<?php

use App\Models\Event;
use App\Payloads\MongoPayloadStore;
use App\Payloads\PayloadStore;
use App\Payloads\PostgresPayloadStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MongoDB\BSON\Binary;
use MongoDB\BSON\UTCDateTime;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->payloads = emptyMongoPayloads();
});

dataset('stores', [
    'postgres' => PostgresPayloadStore::class,
    'mongo' => MongoPayloadStore::class,
]);

/**
 * An event that is ready to be saved, without a body.
 */
function unsavedEvent(): Event
{
    $event = Event::factory()->make(['body' => null, 'idempotency_key' => fake()->uuid(), 'size_bytes' => 0]);
    $event->team_id = $event->source->team_id;

    return $event;
}

describe('every payload store', function () {
    test('stores a new event and gives back the exact bytes, also after reloading it', function (string $storeClass, string $body) {
        $store = app($storeClass);
        $event = unsavedEvent();

        $store->put($event, $body);

        expect($event->exists)->toBeTrue()
            ->and($store->get($event))->toBe($body)
            ->and($store->get(Event::findOrFail($event->id)))->toBe($body);
    })->with('stores')->with([
        'unicode and odd spacing' => "{ \"name\" :  \"Zoë 🚀\",\n\t\"amount\":1.50 ,\"empty\":{} }\r\n",
        'null bytes and invalid utf-8' => "\x00\xff\xfe binary \x00",
        'empty' => '',
        'the largest accepted body' => fn () => random_bytes(config('gateway.max_body_bytes')),
    ]);

    test('storing an event again replaces its body', function (string $storeClass) {
        $store = app($storeClass);
        $event = unsavedEvent();

        $store->put($event, 'first');
        $store->put($event, 'second');

        expect($store->get($event->fresh()))->toBe('second')
            ->and(Event::count())->toBe(1);
    })->with('stores');

    test('has no body for an event it does not hold', function (string $storeClass) {
        $event = Event::factory()->create(['body' => null]);

        expect(app($storeClass)->get($event))->toBeNull();
    })->with('stores');
});

test('the configured store is used for new events', function (string $configured, string $storeClass) {
    config(['gateway.payload_store' => $configured]);

    expect(app(PayloadStore::class))->toBeInstanceOf($storeClass);
})->with([
    ['postgres', PostgresPayloadStore::class],
    ['mongo', MongoPayloadStore::class],
]);

test('the mongo store keeps one document per event, with the body out of the events table', function () {
    $event = unsavedEvent();
    $event->headers = ['x-provider' => ['acme']];

    app(MongoPayloadStore::class)->put($event, "\xff body");

    $document = $this->payloads->findOne(['_id' => $event->id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    expect($event->fresh()->body)->toBeNull()
        ->and($event->payload_ref)->toBe($event->id)
        ->and($document['team_id'])->toBe($event->team_id)
        ->and($document['headers'])->toBe(['x-provider' => ['acme']])
        ->and($document['body'])->toBeInstanceOf(Binary::class)
        ->and($document['body']->getData())->toBe("\xff body")
        ->and($document['received_at'])->toBeInstanceOf(UTCDateTime::class)
        ->and($document['received_at']->toDateTime()->getTimestamp())->toBe($event->received_at->getTimestamp());
});

test('the mongo store has no body once the document has expired', function () {
    $event = moveToMongo(Event::factory()->create());

    $this->payloads->deleteOne(['_id' => $event->id]);

    expect(app(MongoPayloadStore::class)->get($event))->toBeNull();
});

test('mongo payloads expire after the retention period', function () {
    $ttl = collect($this->payloads->listIndexes())->first(fn ($index) => $index->getKey() === ['received_at' => 1]);

    expect($ttl)->not->toBeNull()
        ->and($ttl['expireAfterSeconds'])->toBe(config('gateway.retention_days') * 86_400);
});
