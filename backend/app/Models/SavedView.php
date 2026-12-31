<?php

namespace App\Models;

use App\Support\TenantModel;

/** Saved filters and column layouts. */
class SavedView extends TenantModel
{
    protected $table = 'saved_views';

    protected $casts = [
        'definition' => 'array',
        'is_shared' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }
}
