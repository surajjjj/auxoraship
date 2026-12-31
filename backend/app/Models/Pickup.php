<?php

namespace App\Models;

use App\Support\TenantModel;

/** Pickup request to a courier. */
class Pickup extends TenantModel
{
    protected $table = 'pickups';

    protected $casts = [
        'pickup_date' => 'immutable_date:Y-m-d',
        'expected_packages' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function warehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'warehouse_id');
    }

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function pickupShipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PickupShipment::class, 'pickup_id');
    }
}
