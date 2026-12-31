<?php

namespace App\Models;

use App\Support\TenantModel;

/** COD paid for each AWB. */
class CodRemittanceLine extends TenantModel
{
    protected $table = 'cod_remittance_lines';

    protected $casts = [
        'expected_minor' => 'integer',
        'remitted_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function codRemittance(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CodRemittance::class, 'cod_remittance_id');
    }

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }
}
