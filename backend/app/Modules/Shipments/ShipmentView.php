<?php

namespace App\Modules\Shipments;

use App\Models\AllocationDecision;
use App\Models\Awb;
use App\Models\BookingAttempt;
use App\Models\Shipment;
use App\Modules\Orders\OrderView;
use App\Modules\Tracking\Tracker;

final class ShipmentView
{
    public static function brief(Shipment $s): array
    {
        $svc = $s->courierService;

        return $s->only('id', 'number', 'order_id', 'warehouse_id', 'courier_service_id', 'direction', 'status', 'provider_confirmed_at', 'payment_method', 'cod_amount_minor', 'declared_value_minor', 'currency', 'promised_delivery_on', 'is_test', 'picked_up_at', 'delivered_at', 'last_tracked_at', 'chargeable_weight_g', 'created_at', 'updated_at') + [
            'awb_numbers' => $s->awbs->where('status', 'assigned')->sortByDesc('is_primary')->pluck('awb_number')->values(), 'courier_name' => $svc ? ($svc->courier?->name ?? $svc->integrationAccount?->label) : null, 'service_name' => $svc?->name, 'integration_account_id' => $svc?->integration_account_id,
            'tracking_url' => $s->provider_confirmed_at ? Tracker::publicUrl($s) : null, 'order_number' => $s->order?->order_number,
            'packages' => $s->packages->sortBy('sequence')->map(fn ($p) => $p->only('id', 'sequence', 'weight_g', 'length_mm', 'width_mm', 'height_mm', 'barcode', 'packed_at', 'dispatched_at'))->values(),
            'booking_error' => in_array($s->status, ['booking_failed', 'booking_unknown'], true) && ($t = BookingAttempt::where('shipment_id', $s->id)->orderByDesc('attempt')->first()) ? ['code' => $t->error_code ?? 'unknown', 'message' => $t->error_message ?? ''] : null];
    }

    public static function full(Shipment $s): array
    {
        $s->load('packages.shipmentItems.orderItem.sku', 'awbs', 'courierService.courier', 'courierService.integrationAccount', 'order.orderAddresses');

        return array_replace(self::brief($s), ['packages' => $s->packages->sortBy('sequence')->map(fn ($p) => $p->only('id', 'sequence', 'weight_g', 'length_mm', 'width_mm', 'height_mm', 'barcode', 'packed_at', 'dispatched_at')
            + ['items' => $p->shipmentItems->map(fn ($i) => ['order_item_id' => $i->order_item_id, 'quantity' => $i->quantity, 'name' => $i->orderItem->name, 'sku' => $i->orderItem->sku?->code, 'barcode' => $i->orderItem->sku?->barcode])])->values()]) + [
                'shipping_address' => OrderView::address($s->order->orderAddresses->firstWhere('type', 'shipping')), 'eway_bill_number' => $s->eway_bill_number, 'provider_shipment_id' => $s->provider_shipment_id,
                'attempts' => $s->bookingAttempts()->orderBy('attempt')->get()->map(fn ($a) => $a->only('attempt', 'idempotency_key', 'status', 'error_code', 'error_message', 'created_at', 'resolved_at')),
                'events' => $s->trackingEvents()->orderByDesc('occurred_at')->orderByDesc('created_at')->limit(100)->get()->map(fn ($e) => $e->only('canonical_status', 'provider_status', 'location', 'remarks', 'occurred_at', 'source')),
                'exceptions' => $s->shipmentExceptions()->orderByDesc('created_at')->get()->map(fn ($e) => $e->only('id', 'type', 'status', 'detail', 'created_at')),
                'charges' => $s->shipmentCharges()->get()->map(fn ($c) => $c->only('stage', 'type', 'amount_minor', 'currency')), 'documents' => Documents::list($s),
                'decision' => $s->rate_quote_id ? AllocationDecision::where('selected_quote_id', $s->rate_quote_id)->orderByDesc('created_at')->first()?->only('is_manual_override', 'override_reason', 'explanation') : null];
    }

    public static function event(Shipment $s): array
    {
        $svc = $s->courierService()->with('courier')->first();

        return $s->only('number', 'order_id', 'status', 'direction', 'payment_method', 'cod_amount_minor', 'currency', 'is_test') + ['shipment_id' => $s->id, 'order_number' => $s->order()->value('order_number'), 'awb_numbers' => Awb::where('shipment_id', $s->id)->where('status', 'assigned')->pluck('awb_number')->all(), 'courier' => $svc?->courier?->name ?? $svc?->name];
    }
}
