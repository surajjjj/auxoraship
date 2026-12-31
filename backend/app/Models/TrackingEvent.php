<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Normalised scans, append only. */
class TrackingEvent extends TenantModel
{
    protected $table = 'tracking_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'dedupe_hash' => Bytea::class,
        'occurred_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function awb(): BelongsTo
    {
        return $this->belongsTo(Awb::class, 'awb_id');
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(InboundEvent::class, 'inbound_event_id');
    }
}
