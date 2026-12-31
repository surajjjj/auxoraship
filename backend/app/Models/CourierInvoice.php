<?php

namespace App\Models;

use App\Support\TenantModel;

/** Bill from a courier. */
class CourierInvoice extends TenantModel
{
    protected $table = 'courier_invoices';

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

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function document(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Document::class, 'document_id');
    }

    public function courierInvoiceLines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CourierInvoiceLine::class, 'courier_invoice_id');
    }

    public function billingDisputes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\BillingDispute::class, 'courier_invoice_id');
    }
}
