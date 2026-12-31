<?php

namespace App\Models;

use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A developer application of the tenant. */
class ApiClient extends TenantModel
{
    protected $table = 'api_clients';

    protected $attributes = ['environment' => 'sandbox', 'status' => 'active', 'rate_limit_per_minute' => 120];

    protected $casts = [
        'allowed_ips' => PgArray::class,
        'rate_limit_per_minute' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'api_client_id');
    }

    public function idempotencyKeys(): HasMany
    {
        return $this->hasMany(IdempotencyKey::class, 'api_client_id');
    }

    public function apiUsageDaily(): HasMany
    {
        return $this->hasMany(ApiUsageDaily::class, 'api_client_id');
    }

    public function webhookSubscriptions(): HasMany
    {
        return $this->hasMany(WebhookSubscription::class, 'api_client_id');
    }
}
