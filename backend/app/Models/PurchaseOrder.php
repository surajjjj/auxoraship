<?php

namespace App\Models;

use App\Support\TenantModel;

/** Orders to suppliers. */
class PurchaseOrder extends TenantModel
{
    protected $table = 'purchase_orders';

    protected $casts = [
        'expected_on' => 'immutable_date:Y-m-d',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function vendor(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Vendor::class, 'vendor_id');
    }

    public function warehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'warehouse_id');
    }

    public function purchaseOrderItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PurchaseOrderItem::class, 'purchase_order_id');
    }
}
