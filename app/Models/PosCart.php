<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosCart extends Model
{
    protected $fillable = [
        'client_id',
        'user_id',
        'items',
        'customer_name',
        'customer_phone',
        'customer_email',
        'pos_terminal_id',
        'cashier_user_id',
        'idempotency_key',
        'status',
        'total',
        'cash_amount',
        'transfer_amount',
        'currency',
        'payment_status',
        'payment_reference',
        'authorization_url',
        'receipt_number',
        'paid_at',
        'expires_at',
        'meta',
    ];

    protected $casts = [
        'items' => 'array',
        'meta' => 'array',
        'total' => 'decimal:2',
        'cash_amount' => 'decimal:2',
        'transfer_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
