<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Last serviceability answer from a provider. */
class ServiceabilityCache extends TenantModel
{
    protected $table = 'serviceability_cache';

    protected $casts = [
        'prepaid' => 'boolean',
        'cod' => 'boolean',
        'eta_days' => 'integer',
        'fetched_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function courierService(): BelongsTo
    {
        return $this->belongsTo(CourierService::class, 'courier_service_id');
    }
}
