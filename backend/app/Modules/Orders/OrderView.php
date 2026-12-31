<?php

namespace App\Modules\Orders;

use App\Models\AiPrediction;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Modules\Shipments\ShipmentView;
use App\Support\Phone;

final class OrderView
{
    public static function address(?OrderAddress $a): ?array
    {
        return $a ? ['name' => $a->name, 'phone' => $a->phone_e164, 'line1' => $a->line1, 'line2' => $a->line2, 'landmark' => $a->landmark, 'city' => $a->city, 'state' => $a->state, 'postal_code' => $a->postal_code, 'country' => $a->country] : null;
    }

    public static function brief(Order $o): array
    {
        static $channels = [];
        $ship = $o->orderAddresses->firstWhere('type', 'shipping');
        $last = $o->shipments->where('direction', 'forward')->sortByDesc('created_at')->first();

        return $o->only('id', 'external_order_id', 'sales_channel_id', 'order_number', 'status', 'fulfillment_status', 'payment_method', 'payment_status', 'currency', 'subtotal_minor', 'discount_minor', 'shipping_minor', 'tax_minor', 'total_minor', 'cod_amount_minor', 'warehouse_id', 'store_shipment', 'tags', 'notes', 'buyer_gstin', 'customs', 'placed_at', 'created_at', 'updated_at')
            + ['channel_name' => $channels[$o->sales_channel_id] ??= SalesChannel::find($o->sales_channel_id)?->name, 'shipping_address' => self::address($ship), 'address_quality' => $ship?->quality,
                'items' => $o->orderItems->map(fn ($i) => $i->only('id', 'external_item_id', 'name', 'quantity', 'fulfilled_quantity', 'cancelled_quantity', 'returned_quantity', 'unit_price_minor', 'discount_minor', 'tax_minor', 'total_minor', 'hsn_code', 'sku_id') + ['sku' => $i->sku?->code, 'weight_g' => $i->sku?->weight_g])->values(),
                'shipment' => $last ? ['id' => $last->id, 'number' => $last->number, 'status' => $last->status] : null];
    }

    public static function full(Order $o): array
    {
        $o->load('orderAddresses', 'orderItems.sku', 'shipments');
        $ship = $o->orderAddresses->firstWhere('type', 'shipping');

        return self::brief($o) + ['billing_address' => self::address($o->orderAddresses->firstWhere('type', 'billing')), 'address_issues' => $ship ? AddressCheck::assess($ship->toArray())['issues'] : [],
            'shipments' => $o->shipments->map(fn (Shipment $s) => ShipmentView::brief($s))->values(),
            'customer' => $o->customer ? $o->customer->only('id', 'name', 'email', 'order_count', 'rto_count', 'is_blocked') : null,
            'history' => $o->orderEvents()->orderBy('created_at')->get()->map(fn ($e) => $e->only('event_type', 'from_status', 'to_status', 'source', 'data', 'created_at')),
            'sync' => $o->orderSyncEvents()->orderByDesc('created_at')->limit(20)->get()->map(fn ($e) => $e->only('direction', 'operation', 'status', 'error', 'created_at')),
            'cod_confirmation' => CodConfirm::present($o),
            'risk' => AiPrediction::where('subject_id', $o->id)->orderByDesc('created_at')->limit(6)->get()->unique('type')->map(fn ($p) => $p->only('id', 'type', 'score', 'label', 'reasons', 'model_version', 'created_at'))->values()];
    }

    /** What goes into events: no name, phone or address. */
    public static function event(Order $o): array
    {
        return $o->only('external_order_id', 'order_number', 'status', 'fulfillment_status', 'payment_method', 'total_minor', 'cod_amount_minor', 'currency', 'warehouse_id', 'sales_channel_id') + ['order_id' => $o->id];
    }
}
