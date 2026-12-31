<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Why a courier was chosen. */
class AllocationDecision extends TenantModel
{
    protected $table = 'allocation_decisions';

    protected $attributes = ['is_manual_override' => false];

    public const UPDATED_AT = null;

    protected $casts = [
        'is_manual_override' => 'boolean',
        'explanation' => 'array',
        'created_at' => 'immutable_datetime',
    ];

    public function rateRequest(): BelongsTo
    {
        return $this->belongsTo(RateRequest::class, 'rate_request_id');
    }

    public function selectedQuote(): BelongsTo
    {
        return $this->belongsTo(RateQuote::class, 'selected_quote_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AllocationRule::class, 'rule_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
