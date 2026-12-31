<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Privacy access and erasure requests. */
class DataRequest extends TenantModel
{
    protected $table = 'data_requests';

    protected $attributes = ['status' => 'open'];

    protected $casts = [
        'due_on' => 'immutable_date:Y-m-d',
        'completed_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
