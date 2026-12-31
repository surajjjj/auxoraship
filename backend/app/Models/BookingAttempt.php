<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each call that tried to book. */
class BookingAttempt extends TenantModel
{
    protected $table = 'booking_attempts';

    protected $casts = [
        'attempt' => 'integer',
        'resolved_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function providerRequest(): BelongsTo
    {
        return $this->belongsTo(ProviderRequest::class, 'provider_request_id');
    }
}
