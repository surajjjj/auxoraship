<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** GST invoice to a buyer or from Auxoraship. */
class Invoice extends TenantModel
{
    protected $table = 'invoices';

    protected $attributes = ['cgst_minor' => 0, 'sgst_minor' => 0, 'igst_minor' => 0, 'status' => 'draft'];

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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function invoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'invoice_id');
    }
}
