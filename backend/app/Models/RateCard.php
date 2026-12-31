<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Contract prices, versioned by date. */
class RateCard extends TenantModel
{
    protected $table = 'rate_cards';

    protected $attributes = ['fuel_bp' => 0, 'cod_fixed_minor' => 0, 'cod_bp' => 0, 'status' => 'draft'];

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

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function courierService(): BelongsTo
    {
        return $this->belongsTo(CourierService::class, 'courier_service_id');
    }

    public function rateCardSlabs(): HasMany
    {
        return $this->hasMany(RateCardSlab::class, 'rate_card_id');
    }

    public function rateCardSurcharges(): HasMany
    {
        return $this->hasMany(RateCardSurcharge::class, 'rate_card_id');
    }
}
