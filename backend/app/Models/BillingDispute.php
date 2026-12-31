<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A dispute raised with a courier. */
class BillingDispute extends TenantModel
{
    protected $table = 'billing_disputes';

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'claimed_minor' => 'integer',
        'settled_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function courierInvoice(): BelongsTo
    {
        return $this->belongsTo(CourierInvoice::class, 'courier_invoice_id');
    }

    public function weightDiscrepancy(): BelongsTo
    {
        return $this->belongsTo(WeightDiscrepancy::class, 'weight_discrepancy_id');
    }

    public function codRemittance(): BelongsTo
    {
        return $this->belongsTo(CodRemittance::class, 'cod_remittance_id');
    }
}
