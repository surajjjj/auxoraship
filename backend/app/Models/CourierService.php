<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bookable service on one connected account. */
class CourierService extends TenantModel
{
    protected $table = 'courier_services';

    protected $attributes = ['supports_cod' => false, 'supports_reverse' => false, 'supports_multi_package' => false, 'volumetric_divisor' => 5000, 'is_enabled' => true];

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

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class, 'courier_id');
    }

    public function serviceabilityCache(): HasMany
    {
        return $this->hasMany(ServiceabilityCache::class, 'courier_service_id');
    }

    public function rateCards(): HasMany
    {
        return $this->hasMany(RateCard::class, 'courier_service_id');
    }

    public function rateQuotes(): HasMany
    {
        return $this->hasMany(RateQuote::class, 'courier_service_id');
    }

    public function courierPerformanceDaily(): HasMany
    {
        return $this->hasMany(CourierPerformanceDaily::class, 'courier_service_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'courier_service_id');
    }
}
