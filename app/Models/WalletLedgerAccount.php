<?php

namespace App\Models;

use Database\Factories\WalletLedgerAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class WalletLedgerAccount extends Model
{
    /** @use HasFactory<WalletLedgerAccountFactory> */
    use HasFactory;

    protected $attributes = [
        'normal_balance' => 'credit',
        'balance_minor' => 0,
        'allow_negative_balance' => false,
        'is_active' => true,
    ];

    protected $fillable = [
        'account_code',
        'wallet_id',
        'account_type',
        'normal_balance',
        'asset_code',
        'allow_negative_balance',
        'is_active',
        'metadata',
    ];

    protected $casts = [
        'wallet_id' => 'integer',
        'balance_minor' => 'integer',
        'allow_negative_balance' => 'boolean',
        'is_active' => 'boolean',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $account): void {
            foreach (['account_code', 'wallet_id', 'account_type', 'normal_balance', 'asset_code'] as $attribute) {
                if ($account->isDirty($attribute)) {
                    throw new LogicException('Ledger account identity fields are immutable.');
                }
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Ledger accounts cannot be deleted; deactivate them instead.');
        });
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerAsset::class, 'asset_code', 'asset_code');
    }

    public function postings(): HasMany
    {
        return $this->hasMany(WalletLedgerPosting::class)->orderBy('id');
    }
}
