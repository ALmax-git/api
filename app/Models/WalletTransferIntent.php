<?php

namespace App\Models;

use Database\Factories\WalletTransferIntentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransferIntent extends Model
{
    /** @use HasFactory<WalletTransferIntentFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'user_id',
        'wallet_id',
        'recipient_wallet_id',
        'asset_id',
        'idempotency_key',
        'reference',
        'principal_minor',
        'fee_minor',
        'vat_minor',
        'total_minor',
        'status',
        'wallet_ledger_transaction_id',
        'transaction_id',
        'metadata',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'wallet_id' => 'integer',
        'recipient_wallet_id' => 'integer',
        'asset_id' => 'integer',
        'principal_minor' => 'integer',
        'fee_minor' => 'integer',
        'vat_minor' => 'integer',
        'total_minor' => 'integer',
        'wallet_ledger_transaction_id' => 'integer',
        'transaction_id' => 'integer',
        'metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function recipientWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'recipient_wallet_id');
    }

    public function ledgerTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerTransaction::class, 'wallet_ledger_transaction_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
