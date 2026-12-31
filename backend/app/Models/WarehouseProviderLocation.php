<?php

namespace App\Models;

use App\Support\TenantModel;

/** The same warehouse registered with a courier. */
class WarehouseProviderLocation extends TenantModel
{
    protected $table = 'warehouse_provider_locations';

    protected $casts = [
        'verified_at' => 'immutable_datetime',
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
}
