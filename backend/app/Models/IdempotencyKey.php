<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Stored result of each write request. */
class IdempotencyKey extends TenantModel
{
    protected $table = 'idempotency_keys';

    protected $casts = [
        'request_hash' => Bytea::class,
        'response_status' => 'integer',
        'response_body' => 'array',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
