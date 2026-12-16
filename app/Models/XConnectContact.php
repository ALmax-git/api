<?php

namespace App\Models;

use Database\Factories\XConnectContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class XConnectContact extends Model
{
    /** @use HasFactory<XConnectContactFactory> */
    use HasFactory;

    protected $table = 'xconnect_contacts';

    protected $fillable = ['user_id', 'contact_user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contactUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_user_id');
    }
}
