<?php

namespace App\Models;

use App\Support\TenantModel;

/** Suppliers. */
class Vendor extends TenantModel
{
    protected $table = 'vendors';

    protected $casts = [
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function purchaseOrders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PurchaseOrder::class, 'vendor_id');
    }
}
