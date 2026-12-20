<?php

namespace App\Models;

use Database\Factories\XOAuthApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\Client as PassportClient;

class XOAuthApplication extends Model
{
    /** @use HasFactory<XOAuthApplicationFactory> */
    use HasFactory;

    protected $table = 'x_o_auth_applications';

    protected $fillable = [
        'x_app_id',
        'passport_client_id',
        'subject_key',
        'allowed_scopes',
        'webhook_url',
        'webhook_secret',
        'webhook_events',
        'is_active',
    ];

    protected $hidden = [
        'subject_key',
        'webhook_secret',
    ];

    protected function casts(): array
    {
        return [
            'webhook_secret' => 'encrypted',
            'subject_key' => 'encrypted',
            'allowed_scopes' => 'array',
            'webhook_events' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(XApp::class, 'x_app_id');
    }

    public function passportClient(): BelongsTo
    {
        return $this->belongsTo(PassportClient::class, 'passport_client_id');
    }
}
