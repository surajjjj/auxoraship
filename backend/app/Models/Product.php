<?php

namespace App\Models;

use App\Support\TenantModel;

/** Product master. */
class Product extends TenantModel
{
    protected $table = 'products';

    protected $casts = [
        'tax_rate_bp' => 'integer',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function skus(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Sku::class, 'product_id');
    }
}
