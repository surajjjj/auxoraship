<?php

namespace App\Models;

use App\Support\TenantModel;

/** Labels, invoices, manifests and proof files. */
class Document extends TenantModel
{
    protected $table = 'documents';

    protected $casts = [
        'sha256' => \App\Support\Bytea::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function manifests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Manifest::class, 'document_id');
    }

    public function courierInvoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CourierInvoice::class, 'document_id');
    }

    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Invoice::class, 'document_id');
    }
}
