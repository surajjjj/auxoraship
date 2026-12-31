<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reattempt, address change or RTO request. */
class NdrAction extends TenantModel
{
    protected $table = 'ndr_actions';

    protected $attributes = ['payload' => '{}', 'status' => 'queued'];

    protected $casts = [
        'payload' => 'array',
        'provider_response' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function ndrCase(): BelongsTo
    {
        return $this->belongsTo(NdrCase::class, 'ndr_case_id');
    }
}
