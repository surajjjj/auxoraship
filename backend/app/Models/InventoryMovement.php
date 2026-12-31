<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Every stock change, append only. */
class InventoryMovement extends TenantModel
{
    protected $table = 'inventory_movements';

    public const UPDATED_AT = null;

    protected $casts = [
        'quantity' => 'integer',
        'created_at' => 'immutable_datetime',
    ];

    public function sku(): BelongsTo
    {
        return $this->belongsTo(Sku::class, 'sku_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }
}
