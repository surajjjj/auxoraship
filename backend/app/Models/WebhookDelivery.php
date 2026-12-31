<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One event for one subscription. */
class WebhookDelivery extends TenantModel
{
    protected $table = 'webhook_deliveries';

    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'immutable_datetime',
        'delivered_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function webhookSubscription(): BelongsTo
    {
        return $this->belongsTo(WebhookSubscription::class, 'webhook_subscription_id');
    }

    public function outboxEvent(): BelongsTo
    {
        return $this->belongsTo(OutboxEvent::class, 'outbox_event_id');
    }

    public function replayOf(): BelongsTo
    {
        return $this->belongsTo(WebhookDelivery::class, 'replay_of_id');
    }

    public function webhookDeliveriesByReplayOf(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'replay_of_id');
    }

    public function webhookAttempts(): HasMany
    {
        return $this->hasMany(WebhookAttempt::class, 'webhook_delivery_id');
    }
}
