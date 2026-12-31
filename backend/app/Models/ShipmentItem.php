<?php

namespace App\Models;

use App\Support\TenantModel;

/** Order lines inside a shipment. */
class ShipmentItem extends TenantModel
{
    protected $table = 'shipment_items';

    protected $casts = [
        'quantity' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function orderItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\OrderItem::class, 'order_item_id');
    }

    public function package(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Package::class, 'package_id');
    }
}
