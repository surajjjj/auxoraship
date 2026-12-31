<?php

namespace App\Models;

use App\Support\TenantModel;

/** Privacy access and erasure requests. */
class DataRequest extends TenantModel
{
    protected $table = 'data_requests';

    protected $casts = [
        'due_on' => 'immutable_date:Y-m-d',
        'completed_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function customer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Customer::class, 'customer_id');
    }
}
