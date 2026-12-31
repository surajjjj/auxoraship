<?php

namespace App\Models;

use App\Support\TenantModel;

/** Remote area, handling and other extras. */
class RateCardSurcharge extends TenantModel
{
    protected $table = 'rate_card_surcharges';

    protected $casts = [
        'value' => 'integer',
        'condition' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function rateCard(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\RateCard::class, 'rate_card_id');
    }
}
