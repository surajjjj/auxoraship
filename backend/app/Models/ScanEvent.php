<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Barcode scans at pick, pack and dispatch. */
class ScanEvent extends TenantModel
{
    protected $table = 'scan_events';

    public const UPDATED_AT = null;

    protected $casts = [
        'created_at' => 'immutable_datetime',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
