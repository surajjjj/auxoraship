<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was read from or written to the channel. */
class OrderSyncEvent extends TenantModel
{
    protected $table = 'order_sync_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'created_at' => 'immutable_datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
