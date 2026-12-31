<?php

namespace App\Models;

use App\Support\TenantModel;

/** Current stock per bin and SKU. */
class InventoryLevel extends TenantModel
{
    protected $table = 'inventory_levels';

    protected $casts = [
        'on_hand' => 'integer',
        'reserved' => 'integer',
        'damaged' => 'integer',
        'lock_version' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function warehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'warehouse_id');
    }

    public function location(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Location::class, 'location_id');
    }

    public function sku(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Sku::class, 'sku_id');
    }

    public function inventoryReservations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InventoryReservation::class, 'inventory_level_id');
    }
}
