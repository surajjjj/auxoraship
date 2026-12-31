<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One price from one service. */
class RateQuote extends TenantModel
{
    protected $table = 'rate_quotes';

    protected $casts = [
        'chargeable_weight_g' => 'integer',
        'freight_minor' => 'integer',
        'cod_fee_minor' => 'integer',
        'surcharge_minor' => 'integer',
        'tax_minor' => 'integer',
        'total_minor' => 'integer',
        'eta_days' => 'integer',
        'score' => 'float',
        'score_detail' => 'array',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function rateRequest(): BelongsTo
    {
        return $this->belongsTo(RateRequest::class, 'rate_request_id');
    }

    public function courierService(): BelongsTo
    {
        return $this->belongsTo(CourierService::class, 'courier_service_id');
    }

    public function allocationDecisionsBySelectedQuote(): HasMany
    {
        return $this->hasMany(AllocationDecision::class, 'selected_quote_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'rate_quote_id');
    }
}
