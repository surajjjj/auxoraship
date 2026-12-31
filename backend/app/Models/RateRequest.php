<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One comparison. */
class RateRequest extends TenantModel
{
    protected $table = 'rate_requests';

    protected $attributes = ['destination_country' => 'IN', 'cod_amount_minor' => 0, 'direction' => 'forward'];

    protected $casts = [
        'actual_weight_g' => 'integer',
        'volumetric_weight_g' => 'integer',
        'cod_amount_minor' => 'integer',
        'declared_value_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function rateQuotes(): HasMany
    {
        return $this->hasMany(RateQuote::class, 'rate_request_id');
    }

    public function allocationDecisions(): HasMany
    {
        return $this->hasMany(AllocationDecision::class, 'rate_request_id');
    }
}
