<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class XConnectGroupCallParticipant extends Model
{
    protected $table = 'xconnect_group_call_participants';

    protected $fillable = [
        'group_call_id',
        'user_id',
        'status',
        'joined_at',
        'left_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
        ];
    }

    public function groupCall(): BelongsTo
    {
        return $this->belongsTo(XConnectGroupCall::class, 'group_call_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
