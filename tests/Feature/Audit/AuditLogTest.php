<?php

use App\Enums\TeamRole;
use App\Models\AuditLog;
use App\Models\Destination;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
});

test('rotating a signing secret is recorded without the secret', function () {
    $destination = Destination::factory()->for($this->team)->create();
    $oldSecret = $destination->signing_secret;
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::destinations.show', ['destination' => $destination])->call('rotateSecret');

    $log = AuditLog::sole();
    $row = json_encode(DB::table('audit_logs')->first());

    expect($log->action)->toBe('destination.signing_secret_rotated')
        ->and($log->team_id)->toBe($this->team->id)
        ->and($log->user_id)->toBe($this->owner->id)
        ->and($log->subject->is($destination))->toBeTrue()
        ->and($log->created_at->isToday())->toBeTrue()
        ->and($row)->not->toContain($oldSecret)
        ->not->toContain($destination->fresh()->signing_secret);
});

test('rotating an ingest token is recorded without the token', function () {
    $source = Source::factory()->for($this->team)->create();
    inTeam($this->team);

    Livewire::actingAs($this->owner)->test('pages::sources.show', ['source' => $source])->call('rotateToken');

    $log = AuditLog::sole();

    expect($log->action)->toBe('source.ingest_token_rotated')
        ->and($log->subject->is($source))->toBeTrue()
        ->and(json_encode(DB::table('audit_logs')->first()))->not->toContain($source->fresh()->ingest_token);
});

test('a rotation that is not allowed is not recorded', function () {
    $destination = Destination::factory()->for($this->team)->create();
    inTeam($this->team);

    Livewire::actingAs(memberOf($this->team, TeamRole::Member))->test('pages::destinations.show', ['destination' => $destination])
        ->call('rotateSecret')
        ->assertForbidden();

    expect(DB::table('audit_logs')->count())->toBe(0);
});

test('a team only sees its own audit log', function () {
    $other = Team::factory()->create();
    $otherDestination = Destination::factory()->for($other)->create();
    inTeam($other);
    Livewire::actingAs(memberOf($other, TeamRole::Owner))->test('pages::destinations.show', ['destination' => $otherDestination])->call('rotateSecret');

    inTeam($this->team);

    expect(AuditLog::count())->toBe(0);
});
