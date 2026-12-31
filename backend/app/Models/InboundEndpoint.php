<?php

namespace App\Models;

use App\Support\TenantModel;

/** Unique incoming URL for each account. */
class InboundEndpoint extends TenantModel
{
    protected $table = 'inbound_endpoints';

    protected $casts = [
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function inboundEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InboundEvent::class, 'inbound_endpoint_id');
    }
}
