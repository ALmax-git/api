<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class XConnectGroupCall extends Model
{
    protected $table = 'xconnect_group_calls';

    protected $fillable = [
        'call_id',
        'creator_id',
        'mode',
        'status',
        'expires_at',
    ];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(XConnectGroupCallParticipant::class, 'group_call_id');
    }
}
