<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Handover list given to the rider. */
class Manifest extends TenantModel
{
    protected $table = 'manifests';

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'closed_at' => 'immutable_datetime',
        'handed_over_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function manifestShipments(): HasMany
    {
        return $this->hasMany(ManifestShipment::class, 'manifest_id');
    }
}
