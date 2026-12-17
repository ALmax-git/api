<?php

namespace Database\Factories;

use App\Models\WalletLedgerAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WalletLedgerAccount>
 */
class WalletLedgerAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_code' => 'test:'.Str::uuid(),
            'wallet_id' => null,
            'account_type' => 'test',
            'asset_code' => 'NGN',
            'normal_balance' => 'credit',
            'allow_negative_balance' => false,
            'is_active' => true,
            'metadata' => [],
        ];
    }
}
