<?php

namespace App\Models;

use App\Support\TenantModel;

/** Billing and shipping address snapshot. */
class OrderAddress extends TenantModel
{
    protected $table = 'order_addresses';

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }
}
