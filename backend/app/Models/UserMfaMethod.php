<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\GlobalModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** TOTP, passkey and recovery-code methods. */
class UserMfaMethod extends GlobalModel
{
    protected $table = 'user_mfa_methods';

    protected $casts = [
        'secret_ciphertext' => Bytea::class,
        'confirmed_at' => 'immutable_datetime',
        'last_used_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
