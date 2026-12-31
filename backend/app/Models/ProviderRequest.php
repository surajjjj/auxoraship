<?php

namespace App\Models;

use App\Support\TenantModel;

/** Redacted log of calls to providers. */
class ProviderRequest extends TenantModel
{
    protected $table = 'provider_requests';

    public const UPDATED_AT = null;

    protected $casts = [
        'request_redacted' => 'array',
        'response_status' => 'integer',
        'response_redacted' => 'array',
        'duration_ms' => 'integer',
        'created_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function bookingAttempts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\BookingAttempt::class, 'provider_request_id');
    }

    public function awbs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Awb::class, 'provider_request_id');
    }
}
