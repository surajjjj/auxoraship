<?php

namespace App\Models;

use App\Support\TenantModel;

/** A developer application of the tenant. */
class ApiClient extends TenantModel
{
    protected $table = 'api_clients';

    protected $casts = [
        'allowed_ips' => \App\Support\PgArray::class,
        'rate_limit_per_minute' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function createdBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function apiKeys(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ApiKey::class, 'api_client_id');
    }

    public function idempotencyKeys(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\IdempotencyKey::class, 'api_client_id');
    }

    public function apiUsageDaily(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ApiUsageDaily::class, 'api_client_id');
    }

    public function webhookSubscriptions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WebhookSubscription::class, 'api_client_id');
    }
}
