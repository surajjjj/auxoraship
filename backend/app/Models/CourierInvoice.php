<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bill from a courier. */
class CourierInvoice extends TenantModel
{
    protected $table = 'courier_invoices';

    protected $attributes = ['status' => 'imported'];

    protected $casts = [
        'period_start' => 'immutable_date:Y-m-d',
        'period_end' => 'immutable_date:Y-m-d',
        'subtotal_minor' => 'integer',
        'tax_minor' => 'integer',
        'total_minor' => 'integer',
        'due_on' => 'immutable_date:Y-m-d',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function courierInvoiceLines(): HasMany
    {
        return $this->hasMany(CourierInvoiceLine::class, 'courier_invoice_id');
    }

    public function billingDisputes(): HasMany
    {
        return $this->hasMany(BillingDispute::class, 'courier_invoice_id');
    }
}
