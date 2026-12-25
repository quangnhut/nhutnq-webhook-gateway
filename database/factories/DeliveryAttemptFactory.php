<?php

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryAttempt>
 */
class DeliveryAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'attempt_number' => 1,
            'request_headers' => ['content-type' => 'application/json'],
            'response_status' => 200,
            'response_headers' => [],
            'response_body_snippet' => 'ok',
            'duration_ms' => 120,
            'attempted_at' => now(),
        ];
    }
}
