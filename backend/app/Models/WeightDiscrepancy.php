<?php

namespace App\Models;

use App\Support\TenantModel;

/** Declared weight against billed weight. */
class WeightDiscrepancy extends TenantModel
{
    protected $table = 'weight_discrepancies';

    protected $casts = [
        'declared_weight_g' => 'integer',
        'charged_weight_g' => 'integer',
        'difference_minor' => 'integer',
        'dispute_by' => 'immutable_datetime',
        'evidence_keys' => \App\Support\PgArray::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function courierInvoiceLine(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CourierInvoiceLine::class, 'courier_invoice_line_id');
    }

    public function billingDisputes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\BillingDispute::class, 'weight_discrepancy_id');
    }
}
