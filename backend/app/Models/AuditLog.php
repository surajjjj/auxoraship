<?php

namespace App\Models;

use App\Support\TenantModel;

/** Who did what, append only. */
class AuditLog extends TenantModel
{
    protected $table = 'audit_logs';

    public const UPDATED_AT = null;

    protected $casts = [
        'before_data' => 'array',
        'after_data' => 'array',
        'created_at' => 'immutable_datetime',
    ];
}
