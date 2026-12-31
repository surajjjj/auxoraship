<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Encrypted keys and tokens. */
class IntegrationCredential extends TenantModel
{
    protected $table = 'integration_credentials';

    protected $casts = [
        'ciphertext' => Bytea::class,
        'wrapped_data_key' => Bytea::class,
        'expires_at' => 'immutable_datetime',
        'rotated_at' => 'immutable_datetime',
        'superseded_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }
}
