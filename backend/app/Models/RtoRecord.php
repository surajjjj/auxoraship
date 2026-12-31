<?php

namespace App\Models;

use App\Support\TenantModel;

/** Return to origin journey. */
class RtoRecord extends TenantModel
{
    protected $table = 'rto_records';

    protected $casts = [
        'initiated_at' => 'immutable_datetime',
        'delivered_at' => 'immutable_datetime',
        'rto_charge_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function ndrCase(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\NdrCase::class, 'ndr_case_id');
    }
}
