<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectorRemittance extends Model
{
    protected $fillable = [
        'client_id', 'assignment_id', 'vehicle_id', 'driver_id', 'recorded_by_id',
        'service_date', 'expected_minor', 'received_minor', 'notes', 'amendments',
    ];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'expected_minor' => 'integer',
            'received_minor' => 'integer',
            'amendments' => 'array',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CollectorVehicleAssignment::class, 'assignment_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }
}
