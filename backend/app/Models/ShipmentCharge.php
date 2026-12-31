<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quoted and billed cost of a shipment. */
class ShipmentCharge extends TenantModel
{
    protected $table = 'shipment_charges';

    protected $casts = [
        'amount_minor' => 'integer',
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

    public function journal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'journal_id');
    }
}
