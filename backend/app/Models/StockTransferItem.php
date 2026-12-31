<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** SKUs in a transfer. */
class StockTransferItem extends TenantModel
{
    protected $table = 'stock_transfer_items';

    protected $attributes = ['received_quantity' => 0];

    protected $casts = [
        'quantity' => 'integer',
        'received_quantity' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function sku(): BelongsTo
    {
        return $this->belongsTo(Sku::class, 'sku_id');
    }
}
