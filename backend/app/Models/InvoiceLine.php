<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
