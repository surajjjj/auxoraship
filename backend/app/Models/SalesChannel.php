<?php

namespace App\Models;

use App\Support\TenantModel;

/** A store or marketplace shown to the seller. */
class SalesChannel extends TenantModel
{
    protected $table = 'sales_channels';

    protected $casts = [
        'import_from' => 'immutable_datetime',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function defaultWarehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'default_warehouse_id');
    }

    public function channelListings(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ChannelListing::class, 'sales_channel_id');
    }

    public function orders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Order::class, 'sales_channel_id');
    }
}
