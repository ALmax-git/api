<?php

namespace App\Models;

use Database\Factories\XConnectPresenceSessionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class XConnectPresenceSession extends Model
{
    /** @use HasFactory<XConnectPresenceSessionFactory> */
    use HasFactory;

    protected $table = 'xconnect_presence_sessions';

    protected $fillable = [
        'user_id',
        'device_id',
        'network_mode',
        'client_id',
        'last_seen_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
