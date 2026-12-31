<?php

namespace App\Models;

use App\Support\TenantModel;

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

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function providerRequest(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ProviderRequest::class, 'provider_request_id');
    }
}
