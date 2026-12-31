<?php

namespace App\Models;

use App\Support\TenantModel;

/** Lines to pick. */
class PickListItem extends TenantModel
{
    protected $table = 'pick_list_items';

    protected $casts = [
        'picked_quantity' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function pickList(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\PickList::class, 'pick_list_id');
    }

    public function reservation(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\InventoryReservation::class, 'reservation_id');
    }
}
