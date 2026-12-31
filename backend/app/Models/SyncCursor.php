<?php

namespace App\Models;

use App\Support\TenantModel;

/** Where polling has reached. */
class SyncCursor extends TenantModel
{
    protected $table = 'sync_cursors';

    protected $casts = [
        'last_polled_at' => 'immutable_datetime',
        'next_poll_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }
}
