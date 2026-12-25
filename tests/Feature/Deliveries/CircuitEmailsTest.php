<?php

use App\Enums\DestinationStatus;
use App\Enums\TeamRole;
use App\Jobs\DeliverWebhook;
use App\Jobs\ReleaseWaitingDeliveries;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Team;
use App\Notifications\Destinations\CircuitClosed;
use App\Notifications\Destinations\CircuitOpened;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Queue::fake([DeliverWebhook::class, ReleaseWaitingDeliveries::class]);
    config(['gateway.circuit_breaker_threshold' => 2]);

    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->member = memberOf($this->team, TeamRole::Member);
    $this->outsider = memberOf(Team::factory()->create(), TeamRole::Owner);
    $this->destination = Destination::factory()->create(['team_id' => $this->team->id, 'name' => 'Billing API']);
});

function sendTo(Destination $destination, bool $probe = false): void
{
    $delivery = Delivery::factory()->create(['team_id' => $destination->team_id, 'destination_id' => $destination->id]);

    app()->call([new DeliverWebhook($delivery->id, $probe), 'handle']);
}

it('emails the owners and admins once when the circuit opens', function () {
    Http::fake(['*' => Http::response('', 500)]);

    sendTo($this->destination);
    Notification::assertNothingSent();

    sendTo($this->destination);
    sendTo($this->destination, probe: true);

    Notification::assertSentTo([$this->owner, $this->admin], CircuitOpened::class, fn (CircuitOpened $notification) => $notification->destination->is($this->destination));
    Notification::assertNotSentTo([$this->member, $this->outsider], CircuitOpened::class);
    Notification::assertCount(2);
});

it('emails the owners and admins once when the circuit closes', function () {
    $this->destination->update(['status' => DestinationStatus::CircuitOpen]);
    Http::fake();

    sendTo($this->destination, probe: true);
    sendTo($this->destination);

    Notification::assertSentTo([$this->owner, $this->admin], CircuitClosed::class);
    Notification::assertNotSentTo([$this->member, $this->outsider], CircuitClosed::class);
    Notification::assertCount(2);
});

it('sends no email for failures below the threshold or for a success', function () {
    Http::fakeSequence()->push('', 500)->push('ok')->push('', 500);

    sendTo($this->destination);
    sendTo($this->destination);
    sendTo($this->destination);

    Notification::assertNothingSent();
});

it('names the destination and links to it without showing its URL', function () {
    $this->destination->update(['url' => 'https://receiver.test/hooks?token=secret-value']);
    $mail = (new CircuitOpened($this->destination))->toMail($this->owner);
    $text = implode("\n", [$mail->subject, ...$mail->introLines]);

    expect($mail->subject)->toBe('Deliveries to Billing API are paused')
        ->and($mail->actionUrl)->toBe(route('destinations.show', ['current_team' => $this->team->slug, 'destination' => $this->destination]))
        ->and($text)->not->toContain('secret-value');
});
