<?php

namespace App\Models;

use App\Support\TenantModel;

/** Stock moving between warehouses. */
class StockTransfer extends TenantModel
{
    protected $table = 'stock_transfers';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function fromWarehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'to_warehouse_id');
    }

    public function stockTransferItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\StockTransferItem::class, 'stock_transfer_id');
    }
}
