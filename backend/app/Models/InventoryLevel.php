<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Current stock per bin and SKU. */
class InventoryLevel extends TenantModel
{
    protected $table = 'inventory_levels';

    protected $attributes = ['on_hand' => 0, 'reserved' => 0, 'damaged' => 0, 'lock_version' => 0];

    protected $casts = [
        'on_hand' => 'integer',
        'reserved' => 'integer',
        'damaged' => 'integer',
        'lock_version' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function sku(): BelongsTo
    {
        return $this->belongsTo(Sku::class, 'sku_id');
    }

    public function inventoryReservations(): HasMany
    {
        return $this->hasMany(InventoryReservation::class, 'inventory_level_id');
    }
}
