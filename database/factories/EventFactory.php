<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\Source;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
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
            'idempotency_key' => fn (array $attributes) => hash('sha256', $attributes['body']),
            'method' => 'POST',
            'headers' => ['content-type' => ['application/json']],
            'body' => json_encode(['id' => 'evt_'.fake()->uuid(), 'type' => 'invoice.paid']),
            'content_type' => 'application/json',
            'size_bytes' => fn (array $attributes) => strlen($attributes['body']),
            'source_ip' => fake()->ipv4(),
            'received_at' => now(),
        ];
    }
}
