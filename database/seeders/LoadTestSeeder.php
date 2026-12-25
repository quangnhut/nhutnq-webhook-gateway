<?php

namespace Database\Seeders;

use App\Actions\Destinations\CreateDestination;
use App\Actions\Sources\CreateSource;
use App\Actions\Teams\CreateTeam;
use App\Enums\SourceVerifier;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The team the load test sends to (tests/load): one source without a verifier, connected to a fast destination
 * that answers 200 and a broken one that answers 500. Run it in the load test stack, which has both receivers:
 * php artisan db:seed --class=LoadTestSeeder --force
 */
class LoadTestSeeder extends Seeder
{
    public function run(CreateTeam $createTeam, CreateSource $createSource, CreateDestination $createDestination): void
    {
        $user = User::query()->create([
            'name' => 'Load test',
            'email' => 'load-test-'.Str::lower(Str::random(8)).'@example.com',
            'password' => Str::password(32),
        ]);
        $team = $createTeam->handle($user, 'Load test');

        $source = $createSource->handle($team, ['name' => 'Load test', 'verifier' => SourceVerifier::None]);

        foreach (['Fast receiver' => 'http://receiver-ok/', 'Broken receiver' => 'http://receiver-fail/'] as $name => $url) {
            $destination = $createDestination->handle($team, ['name' => $name, 'url' => $url, 'timeout_seconds' => 5]);
            $team->connections()->create(['source_id' => $source->id, 'destination_id' => $destination->id]);
        }

        $this->command->line($source->ingest_token);
    }
}
