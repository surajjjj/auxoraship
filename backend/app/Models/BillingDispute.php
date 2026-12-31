<?php

namespace App\Models;

use App\Support\TenantModel;

/** A dispute raised with a courier. */
class BillingDispute extends TenantModel
{
    protected $table = 'billing_disputes';

    protected $casts = [
        'claimed_minor' => 'integer',
        'settled_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function courierInvoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CourierInvoice::class, 'courier_invoice_id');
    }

    public function weightDiscrepancy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\WeightDiscrepancy::class, 'weight_discrepancy_id');
    }

    public function codRemittance(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CodRemittance::class, 'cod_remittance_id');
    }
}
