<?php

namespace App\Models;

use App\Support\TenantModel;

/** One comparison. */
class RateRequest extends TenantModel
{
    protected $table = 'rate_requests';

    protected $casts = [
        'actual_weight_g' => 'integer',
        'volumetric_weight_g' => 'integer',
        'cod_amount_minor' => 'integer',
        'declared_value_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }

    public function rateQuotes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateQuote::class, 'rate_request_id');
    }

    public function allocationDecisions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AllocationDecision::class, 'rate_request_id');
    }
}
