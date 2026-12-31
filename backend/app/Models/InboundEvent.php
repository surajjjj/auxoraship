<?php

namespace App\Models;

use App\Support\TenantModel;

/** Raw webhook, saved before processing. */
class InboundEvent extends TenantModel
{
    protected $table = 'inbound_events';

    protected $casts = [
        'headers_redacted' => 'array',
        'body' => \App\Support\Bytea::class,
        'signature_valid' => 'boolean',
        'attempts' => 'integer',
        'next_attempt_at' => 'immutable_datetime',
        'processed_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function inboundEndpoint(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\InboundEndpoint::class, 'inbound_endpoint_id');
    }

    public function replayOf(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\InboundEvent::class, 'replay_of_id');
    }

    public function trackingEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\TrackingEvent::class, 'inbound_event_id');
    }

    public function inboundEventsByReplayOf(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InboundEvent::class, 'replay_of_id');
    }
}
