<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each HTTP try, with its answer. */
class WebhookAttempt extends TenantModel
{
    protected $table = 'webhook_attempts';

    public const UPDATED_AT = null;

    protected $casts = [
        'attempt' => 'integer',
        'response_status' => 'integer',
        'duration_ms' => 'integer',
        'created_at' => 'immutable_datetime',
    ];

    public function webhookDelivery(): BelongsTo
    {
        return $this->belongsTo(WebhookDelivery::class, 'webhook_delivery_id');
    }
}
