<?php

namespace App\Models;

use App\Support\GlobalModel;

/** TOTP, passkey and recovery-code methods. */
class UserMfaMethod extends GlobalModel
{
    protected $table = 'user_mfa_methods';

    protected $casts = [
        'secret_ciphertext' => \App\Support\Bytea::class,
        'confirmed_at' => 'immutable_datetime',
        'last_used_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }
}
