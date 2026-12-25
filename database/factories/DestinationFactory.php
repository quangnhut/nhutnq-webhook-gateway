<?php

namespace Database\Factories;

use App\Enums\DestinationStatus;
use App\Enums\HttpMethod;
use App\Models\Destination;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Destination>
 */
class DestinationFactory extends Factory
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
            'url' => 'https://example.com/webhooks',
            'http_method' => HttpMethod::Post,
            'signing_secret' => 'whsec_'.base64_encode(random_bytes(32)),
            'timeout_seconds' => 10,
            'max_attempts' => 7,
            'status' => DestinationStatus::Active,
        ];
    }
}
