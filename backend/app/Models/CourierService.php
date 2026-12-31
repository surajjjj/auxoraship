<?php

namespace App\Models;

use App\Support\TenantModel;

/** A bookable service on one connected account. */
class CourierService extends TenantModel
{
    protected $table = 'courier_services';

    protected $casts = [
        'supports_cod' => 'boolean',
        'supports_reverse' => 'boolean',
        'supports_multi_package' => 'boolean',
        'max_weight_g' => 'integer',
        'volumetric_divisor' => 'integer',
        'is_enabled' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function courier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Courier::class, 'courier_id');
    }

    public function serviceabilityCache(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ServiceabilityCache::class, 'courier_service_id');
    }

    public function rateCards(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateCard::class, 'courier_service_id');
    }

    public function rateQuotes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateQuote::class, 'courier_service_id');
    }

    public function courierPerformanceDaily(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CourierPerformanceDaily::class, 'courier_service_id');
    }

    public function shipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Shipment::class, 'courier_service_id');
    }
}
