<?php

namespace App\Models;

use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vehicle extends Model
{
    protected $fillable = [
        'client_id',
        'driver_id',
        'name',
        'model',
        'model_year',
        'vehicle_condition',
        'condition_notes',
        'plate_number',
        'type',
        'capacity',
        'max_weight',
        'max_volume',
        'cost_modifier',
        'status',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VehicleStatus::class,
            'type' => VehicleType::class,
            'max_weight' => 'integer',
            'max_volume' => 'integer',
            'cost_modifier' => 'float',
            'model_year' => 'integer',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function collectorAssignments(): HasMany
    {
        return $this->hasMany(CollectorVehicleAssignment::class);
    }

    public function currentCollectorAssignment(): HasOne
    {
        return $this->hasOne(CollectorVehicleAssignment::class)
            ->whereNull('effective_until')
            ->latestOfMany();
    }

    public function collectorExpenses(): HasMany
    {
        return $this->hasMany(CollectorExpense::class);
    }
}
