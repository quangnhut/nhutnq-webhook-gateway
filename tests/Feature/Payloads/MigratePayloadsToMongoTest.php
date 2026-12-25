<?php

use App\Actions\Payloads\MovePayloadToMongo;
use App\Models\Event;
use App\Payloads\EventPayloads;
use App\Payloads\MongoPayloadStore;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->payloads = emptyMongoPayloads();
});

test('it moves every body to mongodb byte for byte, in chunks', function () {
    $bodies = ['{"a":1}', "\x00\xff binary", " { \"name\": \"Zoë\" }\r\n"];
    $events = collect($bodies)->map(fn (string $body) => Event::factory()->create(['body' => $body]));

    $this->artisan('payloads:migrate-to-mongo', ['--chunk' => 2])
        ->expectsOutput('Moved 2 bodies so far.')
        ->expectsOutput('Moved 3 bodies to MongoDB.')
        ->assertSuccessful();

    foreach ($events as $index => $event) {
        $event->refresh();

        expect($event->body)->toBeNull()
            ->and($event->payload_ref)->toBe($event->id)
            ->and(app(EventPayloads::class)->body($event))->toBe($bodies[$index]);
    }

    expect($this->payloads->countDocuments())->toBe(3);
});

test('running it twice changes nothing the second time', function () {
    $event = Event::factory()->create(['body' => '{"once":true}']);

    $this->artisan('payloads:migrate-to-mongo')->assertSuccessful();
    $after = $event->fresh()->getAttributes();

    $this->artisan('payloads:migrate-to-mongo')
        ->expectsOutput('Moved 0 bodies to MongoDB.')
        ->assertSuccessful();

    expect($event->fresh()->getAttributes())->toBe($after)
        ->and($this->payloads->countDocuments())->toBe(1)
        ->and(app(EventPayloads::class)->body($event->fresh()))->toBe('{"once":true}');
});

test('it carries on where a stopped run left off', function () {
    [$done, $left] = Event::factory()->count(2)->create();
    app(MovePayloadToMongo::class)->handle($done->id);

    $this->artisan('payloads:migrate-to-mongo')
        ->expectsOutput('Moved 1 bodies to MongoDB.')
        ->assertSuccessful();

    expect($left->fresh()->payload_ref)->toBe($left->id)
        ->and($this->payloads->countDocuments())->toBe(2);
});

test('it leaves bodies older than the retention period in postgresql', function () {
    $old = Event::factory()->create(['received_at' => now()->subDays(config('gateway.retention_days') + 1)]);
    $recent = Event::factory()->create();

    $this->artisan('payloads:migrate-to-mongo')
        ->expectsOutput('Moved 1 bodies to MongoDB.')
        ->expectsOutput('Left 1 bodies older than the retention period in PostgreSQL: in MongoDB they would expire at once.')
        ->assertSuccessful();

    expect($old->fresh()->body)->not->toBeNull()
        ->and($old->fresh()->payload_ref)->toBeNull()
        ->and($recent->fresh()->payload_ref)->not->toBeNull();
});

test('a body that does not match after copying stays in postgresql', function () {
    $event = Event::factory()->create(['body' => '{"original":true}']);
    app()->instance(MongoPayloadStore::class, new class extends MongoPayloadStore
    {
        public function get(Event $event): ?string
        {
            return '{"corrupted":true}';
        }
    });

    $this->artisan('payloads:migrate-to-mongo')
        ->expectsOutput("The body of event {$event->id} read back from MongoDB does not match.")
        ->expectsOutput('1 bodies did not match after copying and were left in PostgreSQL. Run the command again to retry them.')
        ->assertFailed();

    expect($event->fresh())
        ->body->toBe('{"original":true}')
        ->payload_ref->toBeNull();
});
