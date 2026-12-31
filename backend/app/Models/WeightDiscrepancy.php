<?php

namespace App\Models;

use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Declared weight against billed weight. */
class WeightDiscrepancy extends TenantModel
{
    protected $table = 'weight_discrepancies';

    protected $attributes = ['status' => 'open', 'evidence_keys' => '{}'];

    protected $casts = [
        'declared_weight_g' => 'integer',
        'charged_weight_g' => 'integer',
        'difference_minor' => 'integer',
        'dispute_by' => 'immutable_datetime',
        'evidence_keys' => PgArray::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function courierInvoiceLine(): BelongsTo
    {
        return $this->belongsTo(CourierInvoiceLine::class, 'courier_invoice_line_id');
    }

    public function billingDisputes(): HasMany
    {
        return $this->hasMany(BillingDispute::class, 'weight_discrepancy_id');
    }
}
