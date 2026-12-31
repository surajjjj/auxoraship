<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A failed delivery that needs action. */
class NdrCase extends TenantModel
{
    protected $table = 'ndr_cases';

    protected $attributes = ['attempt_count' => 1, 'status' => 'open'];

    protected $casts = [
        'attempt_count' => 'integer',
        'respond_by' => 'immutable_datetime',
        'resolved_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function ndrActions(): HasMany
    {
        return $this->hasMany(NdrAction::class, 'ndr_case_id');
    }

    public function rtoRecords(): HasMany
    {
        return $this->hasMany(RtoRecord::class, 'ndr_case_id');
    }
}
