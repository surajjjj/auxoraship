<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Buyer, one row per phone per tenant. */
class Customer extends TenantModel
{
    protected $table = 'customers';

    protected $attributes = ['order_count' => 0, 'rto_count' => 0, 'is_blocked' => false];

    protected $casts = [
        'phone_hash' => Bytea::class,
        'order_count' => 'integer',
        'rto_count' => 'integer',
        'is_blocked' => 'boolean',
        'anonymised_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'customer_id');
    }

    public function dataRequests(): HasMany
    {
        return $this->hasMany(DataRequest::class, 'customer_id');
    }
}
