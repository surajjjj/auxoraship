<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One billed charge. */
class CourierInvoiceLine extends TenantModel
{
    protected $table = 'courier_invoice_lines';

    protected $attributes = ['tax_minor' => 0, 'match_status' => 'unmatched'];

    protected $casts = [
        'line_number' => 'integer',
        'billed_weight_g' => 'integer',
        'amount_minor' => 'integer',
        'tax_minor' => 'integer',
        'expected_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function courierInvoice(): BelongsTo
    {
        return $this->belongsTo(CourierInvoice::class, 'courier_invoice_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function shipmentCharges(): HasMany
    {
        return $this->hasMany(ShipmentCharge::class, 'courier_invoice_line_id');
    }

    public function weightDiscrepancies(): HasMany
    {
        return $this->hasMany(WeightDiscrepancy::class, 'courier_invoice_line_id');
    }
}
