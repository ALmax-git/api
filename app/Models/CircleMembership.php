<?php

namespace App\Models;

use Database\Factories\CircleMembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CircleMembership extends Model
{
    /** @use HasFactory<CircleMembershipFactory> */
    use HasFactory;

    public const string Active = 'active';

    public const string Member = 'member';

    public const string Lead = 'lead';

    public const string Requested = 'requested';

    public const string Invited = 'invited';

    public const string Denied = 'denied';

    protected $fillable = [
        'circle_id',
        'user_id',
        'invited_by_id',
        'role',
        'status',
        'joined_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }

    public function circle(): BelongsTo
    {
        return $this->belongsTo(Circle::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }
}
