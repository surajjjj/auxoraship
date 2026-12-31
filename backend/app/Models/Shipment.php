<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One consignment with one courier service. */
class Shipment extends TenantModel
{
    protected $table = 'shipments';

    protected $attributes = ['direction' => 'forward', 'status' => 'draft', 'cod_amount_minor' => 0, 'is_test' => false];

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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function courierService(): BelongsTo
    {
        return $this->belongsTo(CourierService::class, 'courier_service_id');
    }

    public function rateQuote(): BelongsTo
    {
        return $this->belongsTo(RateQuote::class, 'rate_quote_id');
    }

    public function shipmentItems(): HasMany
    {
        return $this->hasMany(ShipmentItem::class, 'shipment_id');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'shipment_id');
    }

    public function bookingAttempts(): HasMany
    {
        return $this->hasMany(BookingAttempt::class, 'shipment_id');
    }

    public function awbs(): HasMany
    {
        return $this->hasMany(Awb::class, 'shipment_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'shipment_id');
    }

    public function pickupShipments(): HasMany
    {
        return $this->hasMany(PickupShipment::class, 'shipment_id');
    }

    public function manifestShipments(): HasMany
    {
        return $this->hasMany(ManifestShipment::class, 'shipment_id');
    }

    public function shipmentExceptions(): HasMany
    {
        return $this->hasMany(ShipmentException::class, 'shipment_id');
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(TrackingEvent::class, 'shipment_id');
    }

    public function ndrCases(): HasMany
    {
        return $this->hasMany(NdrCase::class, 'shipment_id');
    }

    public function rtoRecords(): HasMany
    {
        return $this->hasMany(RtoRecord::class, 'shipment_id');
    }

    public function returnsByReverseShipment(): HasMany
    {
        return $this->hasMany(ReturnRequest::class, 'reverse_shipment_id');
    }

    public function shipmentCharges(): HasMany
    {
        return $this->hasMany(ShipmentCharge::class, 'shipment_id');
    }

    public function courierInvoiceLines(): HasMany
    {
        return $this->hasMany(CourierInvoiceLine::class, 'shipment_id');
    }

    public function weightDiscrepancies(): HasMany
    {
        return $this->hasMany(WeightDiscrepancy::class, 'shipment_id');
    }

    public function codRemittanceLines(): HasMany
    {
        return $this->hasMany(CodRemittanceLine::class, 'shipment_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'shipment_id');
    }
}
