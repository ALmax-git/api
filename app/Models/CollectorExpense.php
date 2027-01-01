<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectorExpense extends Model
{
    protected $fillable = [
        'client_id', 'vehicle_id', 'driver_id', 'recorded_by_id', 'category',
        'expense_date', 'amount_minor', 'notes', 'receipt_path', 'receipt_original_name',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'amount_minor' => 'integer',
        ];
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
