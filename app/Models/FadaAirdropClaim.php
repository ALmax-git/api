<?php

namespace App\Models;

use Database\Factories\FadaAirdropClaimFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FadaAirdropClaim extends Model
{
    /** @use HasFactory<FadaAirdropClaimFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'user_id',
        'pool_id',
        'wallet_id',
        'claim_date',
        'streak_days',
        'amount_units',
        'idempotency_key',
        'reference',
        'status',
        'wallet_ledger_transaction_id',
        'transaction_id',
        'metadata',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'pool_id' => 'integer',
        'wallet_id' => 'integer',
        'claim_date' => 'date',
        'streak_days' => 'integer',
        'amount_units' => 'integer',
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

    public function pool(): BelongsTo
    {
        return $this->belongsTo(FadaAirdropPool::class, 'pool_id');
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
