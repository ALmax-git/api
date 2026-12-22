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
        'face_capture_path',
        'location_latitude',
        'location_longitude',
        'location_accuracy_meters',
        'location_captured_at',
        'biometric_consent_at',
        'location_consent_at',
        'identity_document_verified_at',
        'identity_document_verified_by_id',
        'in_person_face_verified_at',
        'in_person_face_verified_by_id',
        'status',
        'review_note',
        'reviewed_by_id',
        'reviewed_at',
    ];

    protected $hidden = [
        'document_number',
        'document_front_path',
        'document_back_path',
        'face_capture_path',
        'location_latitude',
        'location_longitude',
        'location_accuracy_meters',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'legal_name' => 'encrypted',
            'date_of_birth' => 'encrypted',
            'address' => 'encrypted',
            'document_number' => 'encrypted',
            'location_latitude' => 'encrypted',
            'location_longitude' => 'encrypted',
            'location_accuracy_meters' => 'encrypted',
            'review_note' => 'encrypted',
            'location_captured_at' => 'datetime',
            'biometric_consent_at' => 'datetime',
            'location_consent_at' => 'datetime',
            'identity_document_verified_at' => 'datetime',
            'in_person_face_verified_at' => 'datetime',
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

    public function identityDocumentReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'identity_document_verified_by_id');
    }

    public function inPersonFaceReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'in_person_face_verified_by_id');
    }
}
