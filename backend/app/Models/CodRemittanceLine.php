<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** COD paid for each AWB. */
class CodRemittanceLine extends TenantModel
{
    protected $table = 'cod_remittance_lines';

    protected $attributes = ['match_status' => 'unmatched'];

    protected $casts = [
        'expected_minor' => 'integer',
        'remitted_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function codRemittance(): BelongsTo
    {
        return $this->belongsTo(CodRemittance::class, 'cod_remittance_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }
}
