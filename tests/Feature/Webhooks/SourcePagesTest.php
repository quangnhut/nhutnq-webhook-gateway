<?php

use App\Enums\SourceVerifier;
use App\Enums\TeamRole;
use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->otherTeam = Team::factory()->create();
    $this->otherSource = Source::factory()->for($this->otherTeam)->create(['name' => 'Other team source']);
});

test('the source list shows only the team\'s sources', function () {
    Source::factory()->for($this->team)->create(['name' => 'Stripe production']);

    $this->actingAs($this->owner)
        ->get(route('sources.index', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('Stripe production')
        ->assertDontSee('Other team source');
});

test('an owner can create a source with a verifier secret', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.create')
        ->set('form.name', 'GitHub')
        ->set('form.verifier', SourceVerifier::Github->value)
        ->set('form.verifier_secret', 'gh-secret')
        ->call('save')
        ->assertHasNoErrors();

    $source = Source::sole();
    expect($source->team_id)->toBe($this->team->id)
        ->and($source->verifier)->toBe(SourceVerifier::Github)
        ->and($source->verifier_secret)->toBe('gh-secret')
        ->and(strlen($source->ingest_token))->toBe(40);
});

test('a verifier other than none needs a secret', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.create')
        ->set('form.name', 'Stripe')
        ->set('form.verifier', SourceVerifier::Stripe->value)
        ->call('save')
        ->assertHasErrors(['form.verifier_secret' => 'required']);
});

test('a member cannot create sources', function () {
    inTeam($this->team);
    $member = memberOf($this->team, TeamRole::Member);

    Livewire::actingAs($member)->test('pages::sources.create')->assertForbidden();
});

test('saving without a new secret keeps the stored one, and the page never shows it', function () {
    $source = Source::factory()->for($this->team)->create(['verifier' => SourceVerifier::HmacSha256, 'verifier_secret' => 'kept-secret']);
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.show', ['source' => $source])
        ->assertDontSee('kept-secret')
        ->set('form.name', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($source->fresh())
        ->name->toBe('Renamed')
        ->verifier_secret->toBe('kept-secret');
});

test('a source with events cannot be deleted', function () {
    $event = Event::factory()->for($this->team)->create(['source_id' => Source::factory()->for($this->team)]);
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.show', ['source' => $event->source])->call('delete');

    expect($event->source->fresh())->not->toBeNull();
});

test('an owner can delete a source', function () {
    $source = Source::factory()->for($this->team)->create();
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.show', ['source' => $source])
        ->call('delete')
        ->assertRedirect(route('sources.index', ['current_team' => $this->team]));

    expect($source->fresh())->toBeNull();
});

test('another team\'s source cannot be viewed through this team\'s url', function () {
    $this->actingAs($this->owner)
        ->get(route('sources.show', ['current_team' => $this->team, 'source' => $this->otherSource]))
        ->assertNotFound();
});

test('another team\'s source cannot be opened', function () {
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.show', ['source' => $this->otherSource])->assertForbidden();
});

test('someone removed from the team cannot update or delete from a page left open', function () {
    $source = Source::factory()->for($this->team)->create(['name' => 'Original']);
    $admin = memberOf($this->team, TeamRole::Admin);
    inTeam($this->team);

    $savePage = Livewire::actingAs($admin)->test('pages::sources.show', ['source' => $source]);
    $deletePage = Livewire::actingAs($admin)->test('pages::sources.show', ['source' => $source]);
    $this->team->members()->detach($admin);

    $savePage->set('form.name', 'Changed')->call('save')->assertForbidden();
    $deletePage->call('delete')->assertForbidden();

    expect($source->fresh())->name->toBe('Original');
});

test('the source page shows the ingest url', function () {
    $source = Source::factory()->for($this->team)->create();

    $this->actingAs(memberOf($this->team, TeamRole::Member))
        ->get(route('sources.show', ['current_team' => $this->team, 'source' => $source]))
        ->assertOk()
        ->assertSee(url('/in/'.$source->ingest_token));
});

test('an owner can rotate the ingest token', function () {
    $source = Source::factory()->for($this->team)->create();
    $oldToken = $source->ingest_token;
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.show', ['source' => $source])
        ->call('rotateToken')
        ->assertDontSee($oldToken);

    $newToken = $source->fresh()->ingest_token;
    expect($newToken)->not->toBe($oldToken)
        ->and(strlen($newToken))->toBe(40)
        ->and(Source::where('ingest_token', $oldToken)->exists())->toBeFalse();
});

test('a member cannot rotate the ingest token', function () {
    $source = Source::factory()->for($this->team)->create();
    $oldToken = $source->ingest_token;
    inTeam($this->team);

    Livewire::actingAs(memberOf($this->team, TeamRole::Member))->test('pages::sources.show', ['source' => $source])
        ->call('rotateToken')
        ->assertForbidden();

    expect($source->fresh()->ingest_token)->toBe($oldToken);
});
