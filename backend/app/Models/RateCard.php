<?php

namespace App\Models;

use App\Support\TenantModel;

/** Contract prices, versioned by date. */
class RateCard extends TenantModel
{
    protected $table = 'rate_cards';

    protected $casts = [
        'valid_from' => 'immutable_date:Y-m-d',
        'valid_to' => 'immutable_date:Y-m-d',
        'fuel_bp' => 'integer',
        'gst_bp' => 'integer',
        'cod_fixed_minor' => 'integer',
        'cod_bp' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function courierService(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CourierService::class, 'courier_service_id');
    }

    public function rateCardSlabs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateCardSlab::class, 'rate_card_id');
    }

    public function rateCardSurcharges(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateCardSurcharge::class, 'rate_card_id');
    }
}
