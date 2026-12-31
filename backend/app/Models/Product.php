<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Product master. */
class Product extends TenantModel
{
    protected $table = 'products';

    protected $attributes = ['is_active' => true];

    protected $casts = [
        'tax_rate_bp' => 'integer',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function skus(): HasMany
    {
        return $this->hasMany(Sku::class, 'product_id');
    }
}
