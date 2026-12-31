<?php

namespace App\Models;

use App\Support\TenantModel;

/** CSV and report files. */
class ReportExport extends TenantModel
{
    protected $table = 'report_exports';

    protected $casts = [
        'filters' => 'array',
        'expires_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function requestedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'requested_by');
    }
}
