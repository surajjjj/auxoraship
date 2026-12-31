<?php

namespace App\Models;

use App\Support\TenantModel;

/** Domain events saved with the change that made them. */
class OutboxEvent extends TenantModel
{
    protected $table = 'outbox_events';

    protected $casts = [
        'event_version' => 'integer',
        'sequence' => 'integer',
        'payload' => 'array',
        'occurred_at' => 'immutable_datetime',
        'published_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function webhookDeliveries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WebhookDelivery::class, 'outbox_event_id');
    }

    public function automationRunsByTriggerEvent(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AutomationRun::class, 'trigger_event_id');
    }
}
