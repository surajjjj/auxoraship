<?php

namespace App\Models;

use App\Support\TenantModel;

/** Stored result of each write request. */
class IdempotencyKey extends TenantModel
{
    protected $table = 'idempotency_keys';

    protected $casts = [
        'request_hash' => \App\Support\Bytea::class,
        'response_status' => 'integer',
        'response_body' => 'array',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ApiClient::class, 'api_client_id');
    }
}
