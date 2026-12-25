<?php

use App\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\RouteEvent;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Event;
use App\Models\Source;
use App\Payloads\EventPayloads;
use App\Payloads\PayloadStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->payloads = emptyMongoPayloads();
    config(['gateway.payload_store' => 'mongo']);
});

/**
 * Send a raw webhook body to the ingest endpoint.
 */
function ingestRaw(Source $source, string $body): TestResponse
{
    return test()->call('POST', '/in/'.$source->ingest_token, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
}

test('ingest stores the body in mongodb and not in the events table', function () {
    Queue::fake();
    $body = "{ \"name\" :  \"Zoë 🚀\" }\x00\xff";

    ingestRaw(Source::factory()->create(), $body)->assertStatus(202);

    $event = Event::sole();
    expect($event->body)->toBeNull()
        ->and($event->payload_ref)->toBe($event->id)
        ->and($event->size_bytes)->toBe(strlen($body))
        ->and(app(EventPayloads::class)->body($event))->toBe($body);
    Queue::assertPushed(RouteEvent::class, 1);
});

test('a duplicate webhook writes nothing more to mongodb', function () {
    Queue::fake();
    $source = Source::factory()->create();

    ingestRaw($source, '{"id":"evt_1"}')->assertStatus(202);
    ingestRaw($source, '{"id":"evt_1"}')->assertStatus(200);

    expect(Event::count())->toBe(1)
        ->and($this->payloads->countDocuments())->toBe(1);
});

test('when the payload cannot be stored the event is not kept', function () {
    Queue::fake();
    app()->bind(PayloadStore::class, fn () => new class implements PayloadStore
    {
        public function put(Event $event, string $body): void
        {
            $event->save();

            throw new RuntimeException('MongoDB is down.');
        }

        public function get(Event $event): ?string
        {
            return null;
        }
    });

    $this->withoutExceptionHandling();

    expect(fn () => ingestRaw(Source::factory()->create(), '{"a":1}'))->toThrow(RuntimeException::class, 'MongoDB is down.')
        ->and(Event::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('an event in mongodb is filtered and delivered with its exact bytes', function () {
    Queue::fake([DeliverWebhook::class]);
    Http::fake(['*' => Http::response()]);
    $body = '{"type":"invoice.paid","note":"Zoë"}';
    $event = moveToMongo(Event::factory()->create(['body' => $body]));
    $connection = Connection::factory()->create([
        'team_id' => $event->team_id,
        'source_id' => $event->source_id,
        'filter' => ['all' => [['path' => 'body.type', 'op' => 'eq', 'value' => 'invoice.paid']]],
    ]);

    app()->call([new RouteEvent($event->id), 'handle']);
    $delivery = Delivery::sole();
    deliverNow($delivery->id);

    expect($delivery->destination_id)->toBe($connection->destination_id)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Succeeded);
    Http::assertSent(fn (Request $request) => $request->body() === $body);
});

test('a delivery whose payload has expired fails without an attempt and without counting against the destination', function () {
    Queue::fake([DeliverWebhook::class]);
    $delivery = Delivery::factory()->create();
    moveToMongo($delivery->event);
    $this->payloads->deleteMany([]);

    deliverNow($delivery->id);

    $delivery->refresh();
    expect($delivery->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->last_error)->toBe('The event\'s payload has expired, so it cannot be sent.')
        ->and($delivery->attempts()->count())->toBe(0)
        ->and($delivery->destination->fresh()->consecutive_failures)->toBe(0);
    Http::assertNothingSent();
    Queue::assertNotPushed(DeliverWebhook::class);
});
