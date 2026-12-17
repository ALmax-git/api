<?php

namespace Database\Seeders;

use App\Enums\AssetsType;
use App\Models\Asset;
use Illuminate\Database\Seeder;

class FadaAssetSeeder extends Seeder
{
    public function run(): void
    {
        $asset = Asset::withTrashed()->firstOrNew(['code' => 'FADA']);
        $isNewAsset = ! $asset->exists;

        if ($asset->trashed()) {
            $asset->restore();
        }

        $metadata = $asset->metadata ?? [];
        unset($metadata['airdrop_claim_units']);

        $asset->fill([
            'type' => AssetsType::NATIVE->value,
            'label' => 'Core-X FADA',
            'symbol' => 'FADA',
            'is_verified' => true,
            'is_active' => true,
            'description' => 'The fixed-supply Core-X community asset.',
            'source' => 'com.almaxcloud.corex',
            'metadata' => [
                ...$metadata,
                'decimals' => 6,
                'max_supply_units' => '1000000000000',
                'airdrop_cap_units' => '300000000000',
                'airdrop_claim_min_units' => '1000',
                'airdrop_claim_max_units' => '8607',
                'valuation_policy' => 'fee_amount_added_to_asset_value',
                'value_currency' => 'NGN',
                'redemption_promise' => false,
            ],
        ]);

        if ($isNewAsset) {
            $asset->value = '0.000000000000000000';
        }

        $asset->save();
    }
}
