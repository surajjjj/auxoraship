<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function bookingAttempts(): HasMany
    {
        return $this->hasMany(BookingAttempt::class, 'provider_request_id');
    }

    public function awbs(): HasMany
    {
        return $this->hasMany(Awb::class, 'provider_request_id');
    }
}
