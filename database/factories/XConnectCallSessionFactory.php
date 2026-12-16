<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\XConnectCallSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<XConnectCallSession>
 */
class XConnectCallSessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'call_id' => (string) Str::uuid(),
            'caller_id' => User::factory(),
            'recipient_id' => User::factory(),
            'mode' => 'audio',
            'status' => 'ringing',
            'expires_at' => now()->addMinutes(2),
        ];
    }
}
