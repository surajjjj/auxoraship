<?php

namespace App\Models;

use App\Support\TenantModel;

/** What was read from or written to the channel. */
class OrderSyncEvent extends TenantModel
{
    protected $table = 'order_sync_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'created_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }
}
