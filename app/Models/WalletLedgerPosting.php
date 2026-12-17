<?php

namespace App\Models;

use Database\Factories\WalletLedgerPostingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class WalletLedgerPosting extends Model
{
    /** @use HasFactory<WalletLedgerPostingFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'wallet_ledger_transaction_id',
        'wallet_ledger_account_id',
        'side',
        'amount_minor',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Ledger postings are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Ledger postings cannot be deleted.');
        });
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerTransaction::class, 'wallet_ledger_transaction_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WalletLedgerAccount::class, 'wallet_ledger_account_id');
    }
}
