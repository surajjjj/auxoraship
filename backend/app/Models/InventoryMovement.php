<?php

namespace App\Models;

use App\Support\TenantModel;

/** Every stock change, append only. */
class InventoryMovement extends TenantModel
{
    protected $table = 'inventory_movements';

    public const UPDATED_AT = null;

    protected $casts = [
        'quantity' => 'integer',
        'created_at' => 'immutable_datetime',
    ];

    public function sku(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Sku::class, 'sku_id');
    }

    public function location(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Location::class, 'location_id');
    }
}
