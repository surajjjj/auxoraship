<?php

namespace App\Models;

use App\Support\TenantModel;

/** A COD, freight, wallet or order check. */
class ReconciliationRun extends TenantModel
{
    protected $table = 'reconciliation_runs';

    protected $casts = [
        'period_start' => 'immutable_date:Y-m-d',
        'period_end' => 'immutable_date:Y-m-d',
        'matched_count' => 'integer',
        'mismatch_count' => 'integer',
        'difference_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function reconciliationItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReconciliationItem::class, 'reconciliation_run_id');
    }
}
