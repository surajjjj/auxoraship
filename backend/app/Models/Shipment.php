<?php

namespace App\Models;

use App\Support\TenantModel;

/** One consignment with one courier service. */
class Shipment extends TenantModel
{
    protected $table = 'shipments';

    protected $casts = [
        'cod_amount_minor' => 'integer',
        'declared_value_minor' => 'integer',
        'provider_confirmed_at' => 'immutable_datetime',
        'chargeable_weight_g' => 'integer',
        'promised_delivery_on' => 'immutable_date:Y-m-d',
        'picked_up_at' => 'immutable_datetime',
        'delivered_at' => 'immutable_datetime',
        'customs' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }

    public function warehouse(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse::class, 'warehouse_id');
    }

    public function courierService(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CourierService::class, 'courier_service_id');
    }

    public function rateQuote(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\RateQuote::class, 'rate_quote_id');
    }

    public function shipmentItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentItem::class, 'shipment_id');
    }

    public function packages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Package::class, 'shipment_id');
    }

    public function bookingAttempts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\BookingAttempt::class, 'shipment_id');
    }

    public function awbs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Awb::class, 'shipment_id');
    }

    public function documents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Document::class, 'shipment_id');
    }

    public function pickupShipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PickupShipment::class, 'shipment_id');
    }

    public function manifestShipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ManifestShipment::class, 'shipment_id');
    }

    public function shipmentExceptions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentException::class, 'shipment_id');
    }

    public function trackingEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\TrackingEvent::class, 'shipment_id');
    }

    public function ndrCases(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\NdrCase::class, 'shipment_id');
    }

    public function rtoRecords(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RtoRecord::class, 'shipment_id');
    }

    public function returnsByReverseShipment(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReturnRequest::class, 'reverse_shipment_id');
    }

    public function shipmentCharges(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentCharge::class, 'shipment_id');
    }

    public function courierInvoiceLines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CourierInvoiceLine::class, 'shipment_id');
    }

    public function weightDiscrepancies(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WeightDiscrepancy::class, 'shipment_id');
    }

    public function codRemittanceLines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CodRemittanceLine::class, 'shipment_id');
    }

    public function notifications(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Notification::class, 'shipment_id');
    }
}
