<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each poll, import or reconcile run. */
class SyncRun extends TenantModel
{
    protected $table = 'sync_runs';

    protected $attributes = ['read_count' => 0, 'changed_count' => 0, 'error_count' => 0];

    protected $casts = [
        'read_count' => 'integer',
        'changed_count' => 'integer',
        'error_count' => 'integer',
        'finished_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }
}
