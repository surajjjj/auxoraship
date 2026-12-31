<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }
}
