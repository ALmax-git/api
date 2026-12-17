<?php

namespace App\Models;

use Database\Factories\WalletLedgerAssetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class WalletLedgerAsset extends Model
{
    /** @use HasFactory<WalletLedgerAssetFactory> */
    use HasFactory;

    protected $primaryKey = 'asset_code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'asset_code',
        'name',
        'asset_scale',
        'reference_value_minor',
        'reference_currency_code',
        'is_enabled',
        'transfer_enabled',
        'metadata',
    ];

    protected $casts = [
        'asset_scale' => 'integer',
        'reference_value_minor' => 'integer',
        'is_enabled' => 'boolean',
        'transfer_enabled' => 'boolean',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $asset): void {
            $hasReferenceValue = $asset->reference_value_minor !== null;
            $hasReferenceCurrency = $asset->reference_currency_code !== null;

            if ($hasReferenceValue !== $hasReferenceCurrency) {
                throw new LogicException('Asset reference value and currency must both be set or both be null.');
            }

            if ($hasReferenceValue && $asset->reference_value_minor < 1) {
                throw new LogicException('An asset reference value must be positive.');
            }
        });

        static::updating(function (self $asset): void {
            foreach (['asset_code', 'asset_scale'] as $attribute) {
                if ($asset->isDirty($attribute)) {
                    throw new LogicException('Ledger asset codes and precision are immutable.');
                }
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Ledger assets cannot be deleted.');
        });
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(WalletLedgerAccount::class, 'asset_code', 'asset_code');
    }
}
