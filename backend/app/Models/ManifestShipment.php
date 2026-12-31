<?php

namespace App\Models;

use App\Support\TenantModel;

/** Shipments on a manifest. */
class ManifestShipment extends TenantModel
{
    protected $table = 'manifest_shipments';

    protected $casts = [
        'scanned_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function manifest(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Manifest::class, 'manifest_id');
    }

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }
}
