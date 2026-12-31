<?php

namespace App\Models;

use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quality check at the warehouse. */
class ReturnInspection extends TenantModel
{
    protected $table = 'return_inspections';

    protected $attributes = ['photos' => '{}'];

    protected $casts = [
        'quantity' => 'integer',
        'photos' => PgArray::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function returnItem(): BelongsTo
    {
        return $this->belongsTo(ReturnItem::class, 'return_item_id');
    }

    public function inspectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }
}
