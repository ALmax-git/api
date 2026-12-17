<?php

namespace App\Models;

use Database\Factories\WalletLedgerTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class WalletLedgerTransaction extends Model
{
    /** @use HasFactory<WalletLedgerTransactionFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'source',
        'idempotency_key',
        'payload_hash',
        'asset_code',
        'transaction_type',
        'description',
        'metadata',
        'actor_user_id',
        'posted_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'posted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Posted ledger transactions are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Posted ledger transactions cannot be deleted.');
        });
    }

    public function postings(): HasMany
    {
        return $this->hasMany(WalletLedgerPosting::class)->orderBy('id');
    }
}
