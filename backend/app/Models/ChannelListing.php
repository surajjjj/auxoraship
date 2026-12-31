<?php

namespace App\Models;

use App\Support\TenantModel;

/** Maps a channel product to a SKU. */
class ChannelListing extends TenantModel
{
    protected $table = 'channel_listings';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function salesChannel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\SalesChannel::class, 'sales_channel_id');
    }

    public function sku(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Sku::class, 'sku_id');
    }
}
