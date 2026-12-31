<?php

namespace App\Models;

use App\Support\TenantModel;

/** Courier choice rules. */
class AllocationRule extends TenantModel
{
    protected $table = 'allocation_rules';

    protected $casts = [
        'priority' => 'integer',
        'conditions' => 'array',
        'courier_service_ids' => \App\Support\PgArray::class,
        'max_price_minor' => 'integer',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function allocationDecisionsByRule(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AllocationDecision::class, 'rule_id');
    }
}
