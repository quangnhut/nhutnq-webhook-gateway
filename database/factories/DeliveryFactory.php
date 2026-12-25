<?php

namespace Database\Factories;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Delivery>
 */
class DeliveryFactory extends Factory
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
            'event_id' => fn (array $attributes) => Event::factory()->state(['team_id' => $attributes['team_id']]),
            'destination_id' => fn (array $attributes) => Destination::factory()->state(['team_id' => $attributes['team_id']]),
            'status' => DeliveryStatus::Pending,
            'attempt_count' => 0,
        ];
    }
}
