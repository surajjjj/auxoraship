<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pickup request to a courier. */
class Pickup extends TenantModel
{
    protected $table = 'pickups';

    protected $attributes = ['status' => 'requested'];

    protected $casts = [
        'pickup_date' => 'immutable_date:Y-m-d',
        'expected_packages' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function pickupShipments(): HasMany
    {
        return $this->hasMany(PickupShipment::class, 'pickup_id');
    }
}
