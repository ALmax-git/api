<?php

namespace Database\Factories;

use App\Models\FadaAirdropClaim;
use App\Models\FadaAirdropPool;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FadaAirdropClaim>
 */
class FadaAirdropClaimFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $claimDate = now()->toDateString();

        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'pool_id' => FadaAirdropPool::factory(),
            'wallet_id' => 1,
            'claim_date' => $claimDate,
            'streak_days' => 2,
            'amount_units' => fake()->numberBetween(1_000, 8_607),
            'idempotency_key' => (string) Str::uuid(),
            'reference' => 'fada-'.Str::lower(str_replace('-', '', (string) Str::uuid())),
            'status' => 'claimed',
            'metadata' => [],
        ];
    }
}
