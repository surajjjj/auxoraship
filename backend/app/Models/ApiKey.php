<?php

namespace App\Models;

use App\Support\TenantModel;

/** Hashed API keys, shown once at creation. */
class ApiKey extends TenantModel
{
    protected $table = 'api_keys';

    protected $casts = [
        'key_hash' => \App\Support\Bytea::class,
        'scopes' => \App\Support\PgArray::class,
        'expires_at' => 'immutable_datetime',
        'last_used_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ApiClient::class, 'api_client_id');
    }
}
