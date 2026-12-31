<?php

namespace App\Models;

use App\Support\TenantModel;

/** Barcode scans at pick, pack and dispatch. */
class ScanEvent extends TenantModel
{
    protected $table = 'scan_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'created_at' => 'immutable_datetime',
    ];

    public function warehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'warehouse_id');
    }

    public function package(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Package::class, 'package_id');
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }
}
