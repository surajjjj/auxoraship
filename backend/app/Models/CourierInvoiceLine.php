<?php

namespace App\Models;

use App\Support\TenantModel;

/** One billed charge. */
class CourierInvoiceLine extends TenantModel
{
    protected $table = 'courier_invoice_lines';

    protected $casts = [
        'line_number' => 'integer',
        'billed_weight_g' => 'integer',
        'amount_minor' => 'integer',
        'tax_minor' => 'integer',
        'expected_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function courierInvoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CourierInvoice::class, 'courier_invoice_id');
    }

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function shipmentCharges(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentCharge::class, 'courier_invoice_line_id');
    }

    public function weightDiscrepancies(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WeightDiscrepancy::class, 'courier_invoice_line_id');
    }
}
