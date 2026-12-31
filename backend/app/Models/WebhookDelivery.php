<?php

namespace App\Models;

use App\Support\TenantModel;

/** One event for one subscription. */
class WebhookDelivery extends TenantModel
{
    protected $table = 'webhook_deliveries';

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'immutable_datetime',
        'delivered_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function webhookSubscription(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\WebhookSubscription::class, 'webhook_subscription_id');
    }

    public function outboxEvent(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\OutboxEvent::class, 'outbox_event_id');
    }

    public function replayOf(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\WebhookDelivery::class, 'replay_of_id');
    }

    public function webhookDeliveriesByReplayOf(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WebhookDelivery::class, 'replay_of_id');
    }

    public function webhookAttempts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WebhookAttempt::class, 'webhook_delivery_id');
    }
}
