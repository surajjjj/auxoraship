<?php

namespace App\Models;

use App\Support\TenantModel;

/** Each poll, import or reconcile run. */
class SyncRun extends TenantModel
{
    protected $table = 'sync_runs';

    protected $casts = [
        'read_count' => 'integer',
        'changed_count' => 'integer',
        'error_count' => 'integer',
        'finished_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }
}
