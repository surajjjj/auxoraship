<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tracking numbers, given by the provider only. */
class Awb extends TenantModel
{
    protected $table = 'awbs';

    protected $attributes = ['is_primary' => true, 'status' => 'assigned'];

    protected $casts = [
        'is_primary' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function providerRequest(): BelongsTo
    {
        return $this->belongsTo(ProviderRequest::class, 'provider_request_id');
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(TrackingEvent::class, 'awb_id');
    }
}
