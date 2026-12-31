<?php

namespace App\Models;

use App\Support\TenantModel;

/** Normalised scans, append only. */
class TrackingEvent extends TenantModel
{
    protected $table = 'tracking_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'dedupe_hash' => \App\Support\Bytea::class,
        'occurred_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function awb(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Awb::class, 'awb_id');
    }

    public function inboundEvent(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\InboundEvent::class, 'inbound_event_id');
    }
}
