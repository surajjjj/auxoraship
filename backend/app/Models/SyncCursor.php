<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }
}
