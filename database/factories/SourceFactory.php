<?php

namespace Database\Factories;

use App\Enums\SourceVerifier;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Source>
 */
class SourceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => fake()->words(2, true),
            'ingest_token' => Str::random(40),
            'verifier' => SourceVerifier::None,
            'is_active' => true,
        ];
    }
}
