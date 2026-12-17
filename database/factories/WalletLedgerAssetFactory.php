<?php

namespace Database\Factories;

use App\Models\WalletLedgerAsset;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WalletLedgerAsset>
 */
class WalletLedgerAssetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_code' => 'TEST-'.Str::upper(Str::random(6)),
            'name' => 'Test Asset',
            'asset_scale' => 2,
            'reference_value_minor' => null,
            'reference_currency_code' => null,
            'is_enabled' => true,
            'transfer_enabled' => true,
            'metadata' => [],
        ];
    }
}
