<?php

namespace App\Models;

use Database\Factories\WalletFundingIntentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletFundingIntent extends Model
{
    /** @use HasFactory<WalletFundingIntentFactory> */
    use HasFactory;

    public const STATUS_INITIALIZING = 'initializing';

    public const STATUS_INITIALIZATION_UNKNOWN = 'initialization_unknown';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'uuid',
        'user_id',
        'wallet_id',
        'idempotency_key',
        'reference',
        'currency_code',
        'principal_minor',
        'fee_minor',
        'vat_minor',
        'total_minor',
        'status',
        'authorization_url',
        'provider_transaction_id',
        'wallet_ledger_transaction_id',
        'transaction_id',
        'failure_code',
        'metadata',
        'initialized_at',
        'settled_at',
        'failed_at',
    ];

    protected $casts = [
        'principal_minor' => 'integer',
        'fee_minor' => 'integer',
        'vat_minor' => 'integer',
        'total_minor' => 'integer',
        'transaction_id' => 'integer',
        'metadata' => 'array',
        'initialized_at' => 'datetime',
        'settled_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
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
