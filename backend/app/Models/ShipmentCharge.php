<?php

namespace App\Models;

use App\Support\TenantModel;

/** Quoted and billed cost of a shipment. */
class ShipmentCharge extends TenantModel
{
    protected $table = 'shipment_charges';

    protected $casts = [
        'amount_minor' => 'integer',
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

    public function journal(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\LedgerJournal::class, 'journal_id');
    }
}
