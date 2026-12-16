<?php

namespace App\Models;

use Database\Factories\XConnectCallSessionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class XConnectCallSession extends Model
{
    /** @use HasFactory<XConnectCallSessionFactory> */
    use HasFactory;

    protected $table = 'xconnect_call_sessions';

    protected $fillable = [
        'call_id',
        'caller_id',
        'recipient_id',
        'mode',
        'status',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function caller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caller_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
