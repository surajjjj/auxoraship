<?php

namespace App\Models;

use App\Support\TenantModel;

/** Tracking numbers, given by the provider only. */
class Awb extends TenantModel
{
    protected $table = 'awbs';

    protected $casts = [
        'is_primary' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function package(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Package::class, 'package_id');
    }

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function providerRequest(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ProviderRequest::class, 'provider_request_id');
    }

    public function trackingEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\TrackingEvent::class, 'awb_id');
    }
}
