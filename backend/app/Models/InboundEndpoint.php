<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Unique incoming URL for each account. */
class InboundEndpoint extends TenantModel
{
    protected $table = 'inbound_endpoints';

    protected $attributes = ['is_active' => true];

    protected $casts = [
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function inboundEvents(): HasMany
    {
        return $this->hasMany(InboundEvent::class, 'inbound_endpoint_id');
    }
}
