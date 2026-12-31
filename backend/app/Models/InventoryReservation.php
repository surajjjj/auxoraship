<?php

namespace App\Models;

use App\Support\TenantModel;

/** Stock held for an order line. */
class InventoryReservation extends TenantModel
{
    protected $table = 'inventory_reservations';

    protected $casts = [
        'quantity' => 'integer',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function orderItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\OrderItem::class, 'order_item_id');
    }

    public function inventoryLevel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\InventoryLevel::class, 'inventory_level_id');
    }

    public function pickListItemsByReservation(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PickListItem::class, 'reservation_id');
    }
}
