<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** CSV and report files. */
class ReportExport extends TenantModel
{
    protected $table = 'report_exports';

    protected $attributes = ['status' => 'queued'];

    protected $casts = [
        'filters' => 'array',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
