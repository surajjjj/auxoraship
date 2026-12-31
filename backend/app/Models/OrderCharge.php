<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tax, discount and fee lines. */
class OrderCharge extends TenantModel
{
    protected $table = 'order_charges';

    protected $casts = [
        'rate_bp' => 'integer',
        'amount_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
