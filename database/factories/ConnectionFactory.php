<?php

namespace Database\Factories;

use App\Models\Connection;
use App\Models\Destination;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Connection>
 */
class ConnectionFactory extends Factory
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
            'source_id' => fn (array $attributes) => Source::factory()->state(['team_id' => $attributes['team_id']]),
            'destination_id' => fn (array $attributes) => Destination::factory()->state(['team_id' => $attributes['team_id']]),
            'is_active' => true,
        ];
    }
}
