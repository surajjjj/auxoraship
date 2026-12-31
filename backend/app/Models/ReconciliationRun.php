<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A COD, freight, wallet or order check. */
class ReconciliationRun extends TenantModel
{
    protected $table = 'reconciliation_runs';

    protected $attributes = ['matched_count' => 0, 'mismatch_count' => 0, 'difference_minor' => 0];

    protected $casts = [
        'period_start' => 'immutable_date:Y-m-d',
        'period_end' => 'immutable_date:Y-m-d',
        'matched_count' => 'integer',
        'mismatch_count' => 'integer',
        'difference_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function reconciliationItems(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'reconciliation_run_id');
    }
}
