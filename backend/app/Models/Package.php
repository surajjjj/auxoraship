<?php

namespace App\Models;

use App\Support\TenantModel;

/** A physical box. */
class Package extends TenantModel
{
    protected $table = 'packages';

    protected $casts = [
        'sequence' => 'integer',
        'weight_g' => 'integer',
        'length_mm' => 'integer',
        'width_mm' => 'integer',
        'height_mm' => 'integer',
        'packed_at' => 'immutable_datetime',
        'dispatched_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function packedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'packed_by');
    }

    public function scanEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ScanEvent::class, 'package_id');
    }

    public function shipmentItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentItem::class, 'package_id');
    }

    public function awbs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Awb::class, 'package_id');
    }
}
