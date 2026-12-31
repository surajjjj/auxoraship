<?php

namespace App\Models;

use App\Support\TenantModel;

/** Items being returned, with reason. */
class ReturnItem extends TenantModel
{
    protected $table = 'return_items';

    protected $casts = [
        'quantity' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function return(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ReturnRequest::class, 'return_id');
    }

    public function orderItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\OrderItem::class, 'order_item_id');
    }

    public function returnInspections(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReturnInspection::class, 'return_item_id');
    }
}
