<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WalletGuardConfirmation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WalletGuardConfirmation>
 */
class WalletGuardConfirmationFactory extends Factory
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
            'purpose' => 'wallet.transfer',
            'token_hash' => fake()->sha256(),
            'expires_at' => now()->addMinutes(2),
            'consumed_at' => null,
        ];
    }
}
