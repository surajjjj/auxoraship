<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A customer URL and its topics. */
class WebhookSubscription extends TenantModel
{
    protected $table = 'webhook_subscriptions';

    protected $attributes = ['status' => 'active', 'consecutive_failures' => 0];

    protected $casts = [
        'topics' => PgArray::class,
        'secret_ciphertext' => Bytea::class,
        'previous_secret_ciphertext' => Bytea::class,
        'previous_secret_expires_at' => 'immutable_datetime',
        'consecutive_failures' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }

    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'webhook_subscription_id');
    }
}
