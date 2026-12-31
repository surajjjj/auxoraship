<?php

namespace App\Models;

use App\Support\TenantModel;

/** Price by zone, direction and weight. */
class RateCardSlab extends TenantModel
{
    protected $table = 'rate_card_slabs';

    protected $casts = [
        'base_weight_g' => 'integer',
        'base_price_minor' => 'integer',
        'step_weight_g' => 'integer',
        'step_price_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function rateCard(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\RateCard::class, 'rate_card_id');
    }
}
