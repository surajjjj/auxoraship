<?php

namespace App\Modules\Automation;

use App\Models\AiPrediction;
use App\Models\NdrCase;
use App\Models\Order;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Models\ShipmentCharge;
use App\Modules\Rates\Zone;

/** The values that rules can look at. */
final class Facts
{
    public static function order(Order $o): array
    {
        $o->loadMissing('orderItems.sku', 'orderAddresses', 'customer', 'warehouse');
        $a = $o->orderAddresses->firstWhere('type', 'shipping');
        $risk = fn (string $t) => ($s = AiPrediction::where('type', $t)->where('subject_id', $o->id)->orderByDesc('created_at')->value('score')) === null ? null : (float) $s;

        return [
            'order' => ['id' => $o->id, 'number' => $o->order_number, 'total' => $o->total_minor / 100, 'cod_amount' => $o->cod_amount_minor / 100, 'payment_method' => $o->payment_method, 'channel' => SalesChannel::where('id', $o->sales_channel_id)->value('name'), 'tags' => $o->tags ?? [], 'status' => $o->status,
                'weight_g' => $o->orderItems->sum(fn ($i) => ($i->sku?->weight_g ?? 0) * ($i->quantity - $i->cancelled_quantity)) ?: null, 'items' => $o->orderItems->sum('quantity'), 'skus' => $o->orderItems->map(fn ($i) => $i->sku?->code)->filter()->values()->all()],
            'destination' => ['postal_code' => $a?->postal_code, 'city' => $a?->city, 'state' => $a?->state, 'country' => $a?->country, 'address_quality' => $a?->quality, 'zone' => $a && $o->warehouse ? Zone::of($o->warehouse->postal_code, (string) $a->postal_code, $a->country) : null],
            'customer' => $o->customer ? $o->customer->only('order_count', 'rto_count', 'is_blocked') : [],
            'risk' => ['rto' => $risk('rto_risk'), 'cod_fraud' => $risk('cod_fraud')],
        ];
    }

    public static function shipment(Shipment $s): array
    {
        $ndr = NdrCase::where('shipment_id', $s->id)->orderByDesc('created_at')->first();

        return self::order($s->order) + [
            'shipment' => ['id' => $s->id, 'number' => $s->number, 'status' => $s->status, 'courier' => $s->courierService?->courier?->name ?? $s->courierService?->name, 'cost' => ShipmentCharge::where('shipment_id', $s->id)->where('stage', 'booked')->sum('amount_minor') / 100,
                'days_late' => $s->promised_delivery_on && ! $s->delivered_at ? max(0, (int) $s->promised_delivery_on->diffInDays(now(), false)) : 0],
            'ndr' => $ndr ? ['id' => $ndr->id, 'reason' => $ndr->reason, 'attempts' => $ndr->attempt_count] : [],
        ];
    }
}
