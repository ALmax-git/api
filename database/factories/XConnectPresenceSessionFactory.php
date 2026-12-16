<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\XConnectPresenceSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<XConnectPresenceSession>
 */
class XConnectPresenceSessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'device_id' => fake()->uuid(),
            'network_mode' => 'main',
            'client_id' => null,
            'last_seen_at' => now(),
            'expires_at' => now()->addSeconds(90),
        ];
    }
}
