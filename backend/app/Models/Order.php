<?php

namespace App\Models;

use App\Support\PgArray;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The normalised order. */
class Order extends TenantModel
{
    protected $table = 'orders';

    protected $attributes = ['status' => 'new', 'fulfillment_status' => 'unfulfilled', 'payment_status' => 'pending', 'discount_minor' => 0, 'shipping_minor' => 0, 'tax_minor' => 0, 'cod_amount_minor' => 0, 'tags' => '{}'];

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
        'tags' => PgArray::class,
        'customs' => 'array',
        'store_shipment' => 'array',
        'package' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'sales_channel_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function orderAddresses(): HasMany
    {
        return $this->hasMany(OrderAddress::class, 'order_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function orderCharges(): HasMany
    {
        return $this->hasMany(OrderCharge::class, 'order_id');
    }

    public function orderEvents(): HasMany
    {
        return $this->hasMany(OrderEvent::class, 'order_id');
    }

    public function orderSyncEvents(): HasMany
    {
        return $this->hasMany(OrderSyncEvent::class, 'order_id');
    }

    public function rateRequests(): HasMany
    {
        return $this->hasMany(RateRequest::class, 'order_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'order_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(ReturnRequest::class, 'order_id');
    }

    public function returnsByExchangeOrder(): HasMany
    {
        return $this->hasMany(ReturnRequest::class, 'exchange_order_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'order_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'order_id');
    }
}
