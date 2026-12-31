<?php

namespace App\Models;

use App\Support\TenantModel;

/** Why a courier was chosen. */
class AllocationDecision extends TenantModel
{
    protected $table = 'allocation_decisions';

    public const UPDATED_AT = null;

    protected $casts = [
        'is_manual_override' => 'boolean',
        'explanation' => 'array',
        'created_at' => 'immutable_datetime',
    ];

    public function rateRequest(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\RateRequest::class, 'rate_request_id');
    }

    public function selectedQuote(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\RateQuote::class, 'selected_quote_id');
    }

    public function rule(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AllocationRule::class, 'rule_id');
    }

    public function decidedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'decided_by');
    }
}
