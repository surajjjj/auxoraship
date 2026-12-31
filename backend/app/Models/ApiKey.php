<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hashed API keys, shown once at creation. */
class ApiKey extends TenantModel
{
    protected $table = 'api_keys';

    protected $attributes = ['scopes' => '{}'];

    protected $casts = [
        'key_hash' => Bytea::class,
        'scopes' => PgArray::class,
        'expires_at' => 'immutable_datetime',
        'last_used_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
