<?php

namespace App\Models;

use App\Support\TenantModel;

/** SKUs in a transfer. */
class StockTransferItem extends TenantModel
{
    protected $table = 'stock_transfer_items';

    protected $casts = [
        'quantity' => 'integer',
        'received_quantity' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function stockTransfer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\StockTransfer::class, 'stock_transfer_id');
    }

    public function sku(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Sku::class, 'sku_id');
    }
}
