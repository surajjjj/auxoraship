<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Status and edit history. */
class OrderEvent extends TenantModel
{
    protected $table = 'order_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'data' => 'array',
        'created_at' => 'immutable_datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
