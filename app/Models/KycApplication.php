<?php

namespace App\Models;

use Database\Factories\KycApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KycApplication extends Model
{
    /** @use HasFactory<KycApplicationFactory> */
    use HasFactory;

    public const string Pending = 'pending';

    public const string UnderReview = 'under_review';

    public const string Approved = 'approved';

    public const string Rejected = 'rejected';

    protected $fillable = [
        'user_id',
        'legal_name',
        'date_of_birth',
        'address',
        'document_type',
        'document_number',
        'document_front_path',
        'document_back_path',
        'status',
        'review_note',
        'reviewed_by_id',
        'reviewed_at',
    ];

    protected $hidden = [
        'document_number',
        'document_front_path',
        'document_back_path',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'legal_name' => 'encrypted',
            'date_of_birth' => 'encrypted',
            'address' => 'encrypted',
            'document_number' => 'encrypted',
            'review_note' => 'encrypted',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }
}
