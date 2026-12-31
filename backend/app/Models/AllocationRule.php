<?php

namespace App\Models;

use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Courier choice rules. */
class AllocationRule extends TenantModel
{
    protected $table = 'allocation_rules';

    protected $attributes = ['courier_service_ids' => '{}', 'is_active' => true];

    protected $casts = [
        'priority' => 'integer',
        'conditions' => 'array',
        'courier_service_ids' => PgArray::class,
        'max_price_minor' => 'integer',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function allocationDecisionsByRule(): HasMany
    {
        return $this->hasMany(AllocationDecision::class, 'rule_id');
    }
}
