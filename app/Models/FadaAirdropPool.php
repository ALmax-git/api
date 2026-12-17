<?php

namespace App\Models;

use Database\Factories\FadaAirdropPoolFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FadaAirdropPool extends Model
{
    /** @use HasFactory<FadaAirdropPoolFactory> */
    use HasFactory;

    protected $fillable = [
        'pool_code',
        'cap_units',
        'distributed_units',
        'is_active',
    ];

    protected $casts = [
        'cap_units' => 'integer',
        'distributed_units' => 'integer',
        'is_active' => 'boolean',
    ];

    public function claims(): HasMany
    {
        return $this->hasMany(FadaAirdropClaim::class, 'pool_id');
    }
}
