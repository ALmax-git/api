<?php

namespace App\Models;

use Database\Factories\CircleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Circle extends Model
{
    /** @use HasFactory<CircleFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'parent_id',
        'created_by_id',
        'name',
        'slug',
        'focus',
        'summary',
        'status',
        'visibility',
        'join_policy',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CircleMembership::class);
    }

    public function activeMemberships(): HasMany
    {
        return $this->memberships()->where('status', CircleMembership::Active);
    }
}
