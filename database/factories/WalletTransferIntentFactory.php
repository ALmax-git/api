<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WalletTransferIntent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WalletTransferIntent>
 */
class WalletTransferIntentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $principalMinor = 100_000;
        $feeMinor = intdiv(($principalMinor * 75) + 5_000, 10_000) + 300;
        $vatMinor = intdiv(($feeMinor * 750) + 5_000, 10_000);

        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'wallet_id' => 1,
            'recipient_wallet_id' => 2,
            'asset_id' => 2,
            'idempotency_key' => (string) Str::uuid(),
            'reference' => 'corex-'.Str::lower(str_replace('-', '', (string) Str::uuid())),
            'principal_minor' => $principalMinor,
            'fee_minor' => $feeMinor,
            'vat_minor' => $vatMinor,
            'total_minor' => $principalMinor + $feeMinor + $vatMinor,
            'status' => 'succeeded',
            'metadata' => [],
        ];
    }
}
