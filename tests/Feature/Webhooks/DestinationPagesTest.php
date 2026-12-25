<?php

use App\Enums\HttpMethod;
use App\Enums\TeamRole;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->otherTeam = Team::factory()->create();
    $this->otherDestination = Destination::factory()->for($this->otherTeam)->create(['name' => 'Other team destination']);
});

test('the destination list shows only the team\'s destinations', function () {
    Destination::factory()->for($this->team)->create(['name' => 'Billing service']);

    $this->actingAs($this->owner)
        ->get(route('destinations.index', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('Billing service')
        ->assertDontSee('Other team destination');
});

test('an owner can create a destination with custom headers', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.create')
        ->set('form.name', 'Billing')
        ->set('form.url', 'https://billing.example.com/hooks')
        ->set('form.http_method', HttpMethod::Put->value)
        ->call('addHeader')
        ->set('form.headers.0.name', 'X-Api-Key')
        ->set('form.headers.0.value', 'key-123')
        ->call('save')
        ->assertHasNoErrors();

    $destination = Destination::sole();
    expect($destination->team_id)->toBe($this->team->id)
        ->and($destination->http_method)->toBe(HttpMethod::Put)
        ->and($destination->custom_headers)->toBe(['X-Api-Key' => 'key-123'])
        ->and($destination->signing_secret)->toStartWith('whsec_');
});

test('custom headers cannot replace the gateway\'s own headers or break the request', function (string $name, string $value, string $error) {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.create')
        ->set('form.name', 'Billing')
        ->set('form.url', 'https://billing.example.com/hooks')
        ->call('addHeader')
        ->set('form.headers.0.name', $name)
        ->set('form.headers.0.value', $value)
        ->call('save')
        ->assertHasErrors([$error]);
})->with([
    'signature header' => ['Webhook-Signature', 'v1,forged', 'form.headers.0.name'],
    'content type' => ['content-type', 'text/plain', 'form.headers.0.name'],
    'line break in value' => ['X-Note', "a\r\nX-Injected: yes", 'form.headers.0.value'],
    'empty new value' => ['X-Api-Key', '', 'form.headers.0.value'],
]);

test('stored header values are never sent to the page and a blank value keeps them', function () {
    $destination = Destination::factory()->for($this->team)->create(['custom_headers' => ['X-Api-Key' => 'stored-key-value']]);
    inTeam($this->team);

    $page = Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination]);

    expect(json_encode($page->snapshot))->not->toContain('stored-key-value');
    $page->assertDontSee('stored-key-value')
        ->assertSet('form.headers', [['name' => 'X-Api-Key', 'value' => '', 'original' => 'X-Api-Key']])
        ->set('form.name', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($destination->fresh())
        ->name->toBe('Renamed')
        ->custom_headers->toBe(['X-Api-Key' => 'stored-key-value']);
});

test('the signing secret is never sent to the page after creation', function () {
    $destination = Destination::factory()->for($this->team)->create();
    inTeam($this->team);

    $page = Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination]);

    expect(json_encode($page->snapshot))->not->toContain($destination->signing_secret);
    $page->assertDontSee($destination->signing_secret);
});

test('a member cannot create destinations', function () {
    inTeam($this->team);

    Livewire::actingAs(memberOf($this->team, TeamRole::Member))->test('pages::destinations.create')->assertForbidden();
});

test('a destination with deliveries cannot be deleted', function () {
    $delivery = Delivery::factory()->for($this->team)->create(['destination_id' => Destination::factory()->for($this->team)]);
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $delivery->destination])->call('delete');

    expect($delivery->destination->fresh())->not->toBeNull();
});

test('an owner can delete a destination', function () {
    $destination = Destination::factory()->for($this->team)->create();
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])
        ->call('delete')
        ->assertRedirect(route('destinations.index', ['current_team' => $this->team]));

    expect($destination->fresh())->toBeNull();
});

test('another team\'s destination cannot be viewed through this team\'s url', function () {
    $this->actingAs($this->owner)
        ->get(route('destinations.show', ['current_team' => $this->team, 'destination' => $this->otherDestination]))
        ->assertNotFound();
});

test('another team\'s destination cannot be opened', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $this->otherDestination])->assertForbidden();
});

test('someone removed from the team cannot update or delete from a page left open', function () {
    $destination = Destination::factory()->for($this->team)->create(['name' => 'Original']);
    $admin = memberOf($this->team, TeamRole::Admin);
    inTeam($this->team);

    $savePage = Livewire::actingAs($admin)->test('pages::destinations.show', ['destination' => $destination]);
    $deletePage = Livewire::actingAs($admin)->test('pages::destinations.show', ['destination' => $destination]);
    $this->team->members()->detach($admin);

    $savePage->set('form.name', 'Changed')->call('save')->assertForbidden();
    $deletePage->call('delete')->assertForbidden();

    expect($destination->fresh())->name->toBe('Original');
});

test('removing a header row deletes the header', function () {
    $destination = Destination::factory()->for($this->team)->create(['custom_headers' => ['X-Keep' => 'a', 'X-Drop' => 'b']]);
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])
        ->call('removeHeader', 1)
        ->call('save')
        ->assertHasNoErrors();

    expect($destination->fresh()->custom_headers)->toBe(['X-Keep' => 'a']);
});

test('the signing secret is shown once after creation', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.create')
        ->set('form.name', 'Billing')
        ->set('form.url', 'https://billing.example.com/hooks')
        ->call('save');

    $destination = Destination::sole();
    $sessionValue = session('revealed_signing_secret.'.$destination->id);
    expect($sessionValue)->not->toContain($destination->signing_secret);

    $page = Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])
        ->assertSee($destination->signing_secret);

    $page->call('$refresh')->assertDontSee($destination->signing_secret);
    expect(json_encode($page->snapshot))->not->toContain($destination->signing_secret);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])
        ->assertDontSee($destination->signing_secret);
});

test('rotating the signing secret keeps the old one as previous and shows the new one once', function () {
    $destination = Destination::factory()->for($this->team)->create();
    $oldSecret = $destination->signing_secret;
    inTeam($this->team);

    $page = Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])
        ->call('rotateSecret');

    $destination->refresh();
    expect($destination->signing_secret)->not->toBe($oldSecret)
        ->toStartWith('whsec_')
        ->and($destination->previous_signing_secret)->toBe($oldSecret);
    $page->assertSee($destination->signing_secret)->assertDontSee($oldSecret);

    $page->call('$refresh')->assertDontSee($destination->signing_secret);
});

test('a new signing secret is 32 random bytes in base64 after the whsec_ prefix', function () {
    $secret = Destination::newSigningSecret();

    expect($secret)->toStartWith('whsec_')
        ->and(strlen(base64_decode(substr($secret, 6), true)))->toBe(32)
        ->and(Destination::newSigningSecret())->not->toBe($secret);
});

test('a member cannot rotate the signing secret', function () {
    $destination = Destination::factory()->for($this->team)->create();
    $oldSecret = $destination->signing_secret;
    inTeam($this->team);

    Livewire::actingAs(memberOf($this->team, TeamRole::Member))->test('pages::destinations.show', ['destination' => $destination])
        ->call('rotateSecret')
        ->assertForbidden();

    expect($destination->fresh()->signing_secret)->toBe($oldSecret);
});

test('a destination url must point to a public address', function (string $url) {
    $this->fakeDns(['internal.example.com' => ['10.0.0.5'], 'mixed.example.com' => ['93.184.215.14', '127.0.0.1'], 'nowhere.example.com' => []]);
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.create')
        ->set('form.name', 'Internal')
        ->set('form.url', $url)
        ->call('save')
        ->assertHasErrors(['form.url']);

    expect(Destination::count())->toBe(0);
})->with([
    'loopback' => 'http://127.0.0.1/hook',
    'cloud metadata' => 'http://169.254.169.254/latest/meta-data',
    'file' => 'file:///etc/passwd',
    'localhost' => 'http://localhost:8080/hook',
    'name resolving to a private address' => 'https://internal.example.com/hook',
    'name resolving to one private address among public ones' => 'https://mixed.example.com/hook',
    'name that does not resolve' => 'https://nowhere.example.com/hook',
    'credentials in the url' => 'https://user:secret@example.com/hook',
]);

test('a destination url cannot be changed to a private address', function () {
    $destination = Destination::factory()->for($this->team)->create(['url' => 'https://example.com/hook']);
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])
        ->set('form.url', 'http://169.254.169.254/latest/meta-data')
        ->call('save')
        ->assertHasErrors(['form.url']);

    expect($destination->fresh()->url)->toBe('https://example.com/hook');
});
