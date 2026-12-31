<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Raw webhook, saved before processing. */
class InboundEvent extends TenantModel
{
    protected $table = 'inbound_events';

    protected $attributes = ['status' => 'received', 'attempts' => 0];

    protected $casts = [
        'headers_redacted' => 'array',
        'body' => Bytea::class,
        'signature_valid' => 'boolean',
        'attempts' => 'integer',
        'next_attempt_at' => 'immutable_datetime',
        'processed_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function inboundEndpoint(): BelongsTo
    {
        return $this->belongsTo(InboundEndpoint::class, 'inbound_endpoint_id');
    }

    public function replayOf(): BelongsTo
    {
        return $this->belongsTo(InboundEvent::class, 'replay_of_id');
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(TrackingEvent::class, 'inbound_event_id');
    }

    public function inboundEventsByReplayOf(): HasMany
    {
        return $this->hasMany(InboundEvent::class, 'replay_of_id');
    }
}
