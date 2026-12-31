<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Remote area, handling and other extras. */
class RateCardSurcharge extends TenantModel
{
    protected $table = 'rate_card_surcharges';

    protected $attributes = ['condition' => '{}'];

    protected $casts = [
        'value' => 'integer',
        'condition' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function rateCard(): BelongsTo
    {
        return $this->belongsTo(RateCard::class, 'rate_card_id');
    }
}
