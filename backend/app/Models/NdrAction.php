<?php

namespace App\Models;

use App\Support\TenantModel;

/** Reattempt, address change or RTO request. */
class NdrAction extends TenantModel
{
    protected $table = 'ndr_actions';

    protected $casts = [
        'payload' => 'array',
        'provider_response' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function ndrCase(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\NdrCase::class, 'ndr_case_id');
    }
}
