<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorefrontOrder extends Model
{
    protected $fillable = [
        'uuid',
        'domain_id',
        'client_id',
        'user_id',
        'idempotency_key',
        'customer_name',
        'customer_email',
        'customer_phone',
        'total',
        'currency',
        'status',
        'payment_reference',
        'authorization_url',
        'provider_fee_minor',
        'wallet_credit_minor',
        'origin',
        'paid_at',
        'expires_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'provider_fee_minor' => 'integer',
            'wallet_credit_minor' => 'integer',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StorefrontOrderItem::class);
    }
}
