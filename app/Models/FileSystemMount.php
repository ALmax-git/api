<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FileSystemMount extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'provider',
        'endpoint',
        'host',
        'port',
        'remote_path',
        'username',
        'password',
        'private_key',
        'public_key',
        'passphrase',
        'host_key_fingerprint',
        'google_account_id',
        'google_account_email',
        'google_access_token',
        'google_refresh_token',
        'google_token_expires_at',
        'enabled',
        'last_checked_at',
    ];

    protected $hidden = [
        'password',
        'private_key',
        'public_key',
        'passphrase',
        'host_key_fingerprint',
        'google_access_token',
        'google_refresh_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'private_key' => 'encrypted',
            'public_key' => 'encrypted',
            'passphrase' => 'encrypted',
            'google_access_token' => 'encrypted',
            'google_refresh_token' => 'encrypted',
            'google_token_expires_at' => 'datetime',
            'enabled' => 'boolean',
            'last_checked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
