<?php

namespace App\Models;

use App\Support\TenantModel;

/** The normalised order. */
class Order extends TenantModel
{
    protected $table = 'orders';

    protected $casts = [
        'subtotal_minor' => 'integer',
        'discount_minor' => 'integer',
        'shipping_minor' => 'integer',
        'tax_minor' => 'integer',
        'total_minor' => 'integer',
        'cod_amount_minor' => 'integer',
        'placed_at' => 'immutable_datetime',
        'source_updated_at' => 'immutable_datetime',
        'cancelled_at' => 'immutable_datetime',
        'tags' => \App\Support\PgArray::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function salesChannel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\SalesChannel::class, 'sales_channel_id');
    }

    public function customer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Customer::class, 'customer_id');
    }

    public function warehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'warehouse_id');
    }

    public function orderAddresses(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\OrderAddress::class, 'order_id');
    }

    public function orderItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\OrderItem::class, 'order_id');
    }

    public function orderCharges(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\OrderCharge::class, 'order_id');
    }

    public function orderEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\OrderEvent::class, 'order_id');
    }

    public function orderSyncEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\OrderSyncEvent::class, 'order_id');
    }

    public function rateRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateRequest::class, 'order_id');
    }

    public function shipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Shipment::class, 'order_id');
    }

    public function returns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReturnRequest::class, 'order_id');
    }

    public function returnsByExchangeOrder(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReturnRequest::class, 'exchange_order_id');
    }

    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Invoice::class, 'order_id');
    }

    public function refunds(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Refund::class, 'order_id');
    }
}
