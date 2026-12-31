<?php

namespace App\Models;

use App\Support\TenantModel;

/** Status and edit history. */
class OrderEvent extends TenantModel
{
    protected $table = 'order_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'data' => 'array',
        'created_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }
}
