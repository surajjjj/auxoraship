<?php

namespace App\Models;

use App\Support\TenantModel;

/** Lines of a GST invoice. */
class InvoiceLine extends TenantModel
{
    protected $table = 'invoice_lines';

    protected $casts = [
        'line_number' => 'integer',
        'quantity' => 'integer',
        'taxable_minor' => 'integer',
        'gst_bp' => 'integer',
        'tax_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function invoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Invoice::class, 'invoice_id');
    }
}
