<?php

namespace App\Models;

use App\Support\TenantModel;

/** Quality check at the warehouse. */
class ReturnInspection extends TenantModel
{
    protected $table = 'return_inspections';

    protected $casts = [
        'quantity' => 'integer',
        'photos' => \App\Support\PgArray::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function returnItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ReturnItem::class, 'return_item_id');
    }

    public function inspectedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'inspected_by');
    }
}
