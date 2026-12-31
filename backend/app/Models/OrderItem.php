<?php

namespace App\Models;

use App\Support\TenantModel;

/** Line items. */
class OrderItem extends TenantModel
{
    protected $table = 'order_items';

    protected $casts = [
        'quantity' => 'integer',
        'fulfilled_quantity' => 'integer',
        'cancelled_quantity' => 'integer',
        'returned_quantity' => 'integer',
        'unit_price_minor' => 'integer',
        'discount_minor' => 'integer',
        'tax_minor' => 'integer',
        'total_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }

    public function sku(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Sku::class, 'sku_id');
    }

    public function inventoryReservations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InventoryReservation::class, 'order_item_id');
    }

    public function shipmentItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentItem::class, 'order_item_id');
    }

    public function returnItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReturnItem::class, 'order_item_id');
    }
}
