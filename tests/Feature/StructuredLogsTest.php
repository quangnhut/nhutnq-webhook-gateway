<?php

use App\Enums\DeliveryStatus;
use App\Enums\DestinationStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\RouteEvent;
use App\Models\Connection;
use App\Models\Delivery;
use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    $this->logFile = tempnam(sys_get_temp_dir(), 'log');
    config([
        'logging.channels.json_test' => [
            'driver' => 'monolog',
            'handler' => StreamHandler::class,
            'with' => ['stream' => $this->logFile],
            'formatter' => JsonFormatter::class,
        ],
        'logging.default' => 'json_test',
    ]);
});

afterEach(function () {
    unlink($this->logFile);
});

/**
 * The JSON log lines written so far.
 *
 * @return array<int, array<string, mixed>>
 */
function jsonLogLines(string $file): array
{
    return array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
}

test('a delivery attempt is logged as json with the event and delivery ids in its context', function () {
    Http::fake(['*' => Http::response('ok')]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);

    $line = collect(jsonLogLines($this->logFile))->sole();
    expect($line['message'])->toBe('Delivery succeeded.')
        ->and($line['level_name'])->toBe('INFO')
        ->and($line['context'])->toMatchArray(['destination_id' => $delivery->destination_id, 'attempt' => 1, 'status_code' => 200])
        ->and($line['extra'])->toMatchArray(['event_id' => $delivery->event_id, 'delivery_id' => $delivery->id]);
});

test('failed attempts are logged as warnings, with the retry or the final failure', function () {
    Http::fake(['*' => Http::sequence()->push('down', 500)->push('nope', 400)]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);
    deliverNow($delivery->id);

    $lines = collect(jsonLogLines($this->logFile));
    expect($lines->pluck('message')->all())->toBe(['Delivery attempt failed, retry scheduled.', 'Delivery failed for good.'])
        ->and($lines->pluck('level_name')->unique()->all())->toBe(['WARNING'])
        ->and($lines[0]['context']['error'])->toBe('The destination responded with HTTP 500.')
        ->and($lines[0]['context']['next_attempt_at'])->not->toBeNull()
        ->and($lines[1]['context']['status_code'])->toBe(400)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Failed);
});

test('a circuit opening is logged', function () {
    Http::fake(['*' => Http::response('down', 500)]);
    config(['gateway.circuit_breaker_threshold' => 1]);
    $delivery = Delivery::factory()->create();

    deliverNow($delivery->id);

    expect($delivery->destination->fresh()->status)->toBe(DestinationStatus::CircuitOpen)
        ->and(collect(jsonLogLines($this->logFile))->pluck('message'))->toContain('Circuit opened: the destination failed too many times in a row.');
});

test('logs never contain the body, custom header values or the signing secret', function () {
    Http::fake(['*' => Http::response('down', 500)]);
    $delivery = Delivery::factory()->create();
    $delivery->event->forceFill(['body' => '{"card":"4242-secret-body"}'])->save();
    $delivery->destination->update(['custom_headers' => ['Authorization' => 'Bearer header-secret-value']]);

    deliverNow($delivery->id);

    expect(file_get_contents($this->logFile))
        ->not->toBeEmpty()
        ->not->toContain('4242-secret-body')
        ->not->toContain('header-secret-value')
        ->not->toContain($delivery->destination->fresh()->signing_secret);
});

test('ingest adds the event id to the log context, which laravel passes on to the jobs it queues', function () {
    Queue::fake();
    $connection = Connection::factory()->create();

    $this->call('POST', '/in/'.$connection->source->ingest_token, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"a":1}')->assertStatus(202);

    $event = Event::sole();
    expect(Context::get('event_id'))->toBe($event->id);
    Queue::assertPushed(RouteEvent::class, fn (RouteEvent $job) => $job->eventId === $event->id);
});
