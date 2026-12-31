<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each mismatch found. */
class ReconciliationItem extends TenantModel
{
    protected $table = 'reconciliation_items';

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'expected_minor' => 'integer',
        'actual_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function reconciliationRun(): BelongsTo
    {
        return $this->belongsTo(ReconciliationRun::class, 'reconciliation_run_id');
    }
}
