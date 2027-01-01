<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectorVehicleAssignment extends Model
{
    protected $fillable = [
        'client_id',
        'vehicle_id',
        'driver_id',
        'assigned_by_id',
        'daily_target_minor',
        'effective_from',
        'effective_until',
    ];

    protected function casts(): array
    {
        return [
            'daily_target_minor' => 'integer',
            'effective_from' => 'date',
            'effective_until' => 'date',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function remittances(): HasMany
    {
        return $this->hasMany(CollectorRemittance::class, 'assignment_id');
    }
}
