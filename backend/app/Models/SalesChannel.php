<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A store or marketplace shown to the seller. */
class SalesChannel extends TenantModel
{
    protected $table = 'sales_channels';

    protected $attributes = ['is_active' => true];

    protected $casts = [
        'import_from' => 'immutable_datetime',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function defaultWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'default_warehouse_id');
    }

    public function channelListings(): HasMany
    {
        return $this->hasMany(ChannelListing::class, 'sales_channel_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'sales_channel_id');
    }
}
