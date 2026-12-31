<?php

namespace App\Models;

use App\Support\TenantModel;

/** A customer URL and its topics. */
class WebhookSubscription extends TenantModel
{
    protected $table = 'webhook_subscriptions';

    protected $casts = [
        'topics' => \App\Support\PgArray::class,
        'secret_ciphertext' => \App\Support\Bytea::class,
        'previous_secret_ciphertext' => \App\Support\Bytea::class,
        'previous_secret_expires_at' => 'immutable_datetime',
        'consecutive_failures' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ApiClient::class, 'api_client_id');
    }

    public function webhookDeliveries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WebhookDelivery::class, 'webhook_subscription_id');
    }
}
