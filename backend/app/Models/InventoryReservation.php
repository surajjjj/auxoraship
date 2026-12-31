<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Stock held for an order line. */
class InventoryReservation extends TenantModel
{
    protected $table = 'inventory_reservations';

    protected $attributes = ['status' => 'held'];

    protected $casts = [
        'quantity' => 'integer',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function inventoryLevel(): BelongsTo
    {
        return $this->belongsTo(InventoryLevel::class, 'inventory_level_id');
    }

    public function pickListItemsByReservation(): HasMany
    {
        return $this->hasMany(PickListItem::class, 'reservation_id');
    }
}
