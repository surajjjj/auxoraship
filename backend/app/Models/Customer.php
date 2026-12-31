<?php

namespace App\Models;

use App\Support\TenantModel;

/** Buyer, one row per phone per tenant. */
class Customer extends TenantModel
{
    protected $table = 'customers';

    protected $casts = [
        'phone_hash' => \App\Support\Bytea::class,
        'order_count' => 'integer',
        'rto_count' => 'integer',
        'is_blocked' => 'boolean',
        'anonymised_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function orders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Order::class, 'customer_id');
    }

    public function notifications(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Notification::class, 'customer_id');
    }

    public function dataRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\DataRequest::class, 'customer_id');
    }
}
