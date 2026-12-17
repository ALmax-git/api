<?php

namespace App\Models;

use Database\Factories\WalletGuardConfirmationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletGuardConfirmation extends Model
{
    /** @use HasFactory<WalletGuardConfirmationFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'purpose',
        'token_hash',
        'expires_at',
        'consumed_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
