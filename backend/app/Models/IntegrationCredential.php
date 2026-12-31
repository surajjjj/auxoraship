<?php

namespace App\Models;

use App\Support\TenantModel;

/** Encrypted keys and tokens. */
class IntegrationCredential extends TenantModel
{
    protected $table = 'integration_credentials';

    protected $casts = [
        'ciphertext' => \App\Support\Bytea::class,
        'wrapped_data_key' => \App\Support\Bytea::class,
        'expires_at' => 'immutable_datetime',
        'rotated_at' => 'immutable_datetime',
        'superseded_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }
}
