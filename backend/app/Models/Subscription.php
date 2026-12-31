<?php

namespace App\Models;

use App\Support\TenantModel;

/** The plan a tenant is on. */
class Subscription extends TenantModel
{
    protected $table = 'subscriptions';

    protected $casts = [
        'period_start' => 'immutable_date:Y-m-d',
        'period_end' => 'immutable_date:Y-m-d',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function plan(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Plan::class, 'plan_id');
    }
}
