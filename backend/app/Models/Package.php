<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function packedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'packed_by');
    }

    public function scanEvents(): HasMany
    {
        return $this->hasMany(ScanEvent::class, 'package_id');
    }

    public function shipmentItems(): HasMany
    {
        return $this->hasMany(ShipmentItem::class, 'package_id');
    }

    public function awbs(): HasMany
    {
        return $this->hasMany(Awb::class, 'package_id');
    }
}
