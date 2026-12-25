<?php

use App\Models\Destination;
use App\Models\Source;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('the source verifier secret is encrypted at rest', function () {
    $source = Source::factory()->create(['verifier_secret' => 'verifier-plain-secret']);

    $raw = DB::table('sources')->where('id', $source->id)->value('verifier_secret');

    expect($raw)->not->toContain('verifier-plain-secret')
        ->and(Crypt::decryptString($raw))->toBe('verifier-plain-secret');
});

test('destination secrets and custom headers are encrypted at rest', function () {
    $destination = Destination::factory()->create([
        'signing_secret' => 'whsec_current-plain',
        'custom_headers' => ['X-Api-Key' => 'header-plain-value'],
    ]);
    $destination->forceFill(['previous_signing_secret' => 'whsec_previous-plain'])->save();

    $raw = DB::table('destinations')->where('id', $destination->id)->first();

    expect($raw->signing_secret)->not->toContain('whsec_current-plain')
        ->and($raw->previous_signing_secret)->not->toContain('whsec_previous-plain')
        ->and($raw->custom_headers)->not->toContain('header-plain-value')
        ->and($raw->custom_headers)->not->toContain('X-Api-Key')
        ->and($destination->fresh()->custom_headers)->toBe(['X-Api-Key' => 'header-plain-value']);
});
