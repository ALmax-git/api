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
        'enabled',
        'last_checked_at',
    ];

    protected $hidden = [
        'password',
        'private_key',
        'public_key',
        'passphrase',
        'host_key_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'private_key' => 'encrypted',
            'public_key' => 'encrypted',
            'passphrase' => 'encrypted',
            'enabled' => 'boolean',
            'last_checked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
