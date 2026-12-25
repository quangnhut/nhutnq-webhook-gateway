<?php

use App\Enums\DeliveryStatus;
use App\Models\Connection;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('delivers an ingested webhook byte-exact to its destination', function () {
    Http::preventStrayRequests();
    Http::fake(['receiver.test/*' => Http::response('ok')]);
    $connection = Connection::factory()->create();
    $connection->destination->update(['url' => 'https://receiver.test/hooks']);
    $body = "{\"type\": \"invoice.paid\",\n  \"amount\": 1.50}";

    $this->call('POST', $connection->source->ingestUrl(), [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
        ->assertAccepted();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://receiver.test/hooks' && $request->body() === $body);
    expect(Delivery::sole()->status)->toBe(DeliveryStatus::Succeeded);
});
