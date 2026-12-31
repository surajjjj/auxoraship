<?php

namespace App\Models;

use App\Support\TenantModel;

/** A failed delivery that needs action. */
class NdrCase extends TenantModel
{
    protected $table = 'ndr_cases';

    protected $casts = [
        'attempt_count' => 'integer',
        'respond_by' => 'immutable_datetime',
        'resolved_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function shipment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipment::class, 'shipment_id');
    }

    public function assignedTo(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'assigned_to');
    }

    public function ndrActions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\NdrAction::class, 'ndr_case_id');
    }

    public function rtoRecords(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RtoRecord::class, 'ndr_case_id');
    }
}
