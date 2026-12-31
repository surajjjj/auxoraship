<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Domain events saved with the change that made them. */
class OutboxEvent extends TenantModel
{
    protected $table = 'outbox_events';

    protected $attributes = ['event_version' => 1];

    protected $casts = [
        'event_version' => 'integer',
        'sequence' => 'integer',
        'payload' => 'array',
        'occurred_at' => 'immutable_datetime',
        'published_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'outbox_event_id');
    }

    public function automationRunsByTriggerEvent(): HasMany
    {
        return $this->hasMany(AutomationRun::class, 'trigger_event_id');
    }
}
