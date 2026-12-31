<?php

namespace App\Models;

use App\Support\TenantModel;

/** Each mismatch found. */
class ReconciliationItem extends TenantModel
{
    protected $table = 'reconciliation_items';

    protected $casts = [
        'expected_minor' => 'integer',
        'actual_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function reconciliationRun(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ReconciliationRun::class, 'reconciliation_run_id');
    }
}
