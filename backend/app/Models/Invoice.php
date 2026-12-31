<?php

namespace App\Models;

use App\Support\TenantModel;

/** GST invoice to a buyer or from Auxoraship. */
class Invoice extends TenantModel
{
    protected $table = 'invoices';

    protected $casts = [
        'issued_on' => 'immutable_date:Y-m-d',
        'taxable_minor' => 'integer',
        'cgst_minor' => 'integer',
        'sgst_minor' => 'integer',
        'igst_minor' => 'integer',
        'total_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }

    public function document(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Document::class, 'document_id');
    }

    public function invoiceLines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InvoiceLine::class, 'invoice_id');
    }
}
