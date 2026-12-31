<?php

namespace App\Models;

use App\Support\TenantModel;

/** Shipments in a pickup. */
class PickupShipment extends TenantModel
{
    protected $table = 'pickup_shipments';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function pickup(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Pickup::class, 'pickup_id');
    }

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }
}
