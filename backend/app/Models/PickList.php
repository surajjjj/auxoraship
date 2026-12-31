<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Picking work for a warehouse. */
class PickList extends TenantModel
{
    protected $table = 'pick_lists';

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function pickListItems(): HasMany
    {
        return $this->hasMany(PickListItem::class, 'pick_list_id');
    }
}
