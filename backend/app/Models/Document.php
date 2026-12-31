<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Labels, invoices, manifests and proof files. */
class Document extends TenantModel
{
    protected $table = 'documents';

    protected $casts = [
        'sha256' => Bytea::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class, 'document_id');
    }

    public function courierInvoices(): HasMany
    {
        return $this->hasMany(CourierInvoice::class, 'document_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'document_id');
    }
}
