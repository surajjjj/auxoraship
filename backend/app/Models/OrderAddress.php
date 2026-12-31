<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Billing and shipping address snapshot. */
class OrderAddress extends TenantModel
{
    protected $table = 'order_addresses';

    protected $attributes = ['quality' => 'unchecked'];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
