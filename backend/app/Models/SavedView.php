<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Saved filters and column layouts. */
class SavedView extends TenantModel
{
    protected $table = 'saved_views';

    protected $attributes = ['is_shared' => false];

    protected $casts = [
        'definition' => 'array',
        'is_shared' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
