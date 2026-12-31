<?php

namespace App\Modules\Finance;

use App\Models\RtoRecord;
use App\Models\Shipment;
use App\Models\ShipmentCharge;
use App\Models\Warehouse;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Rates\CardPricer;
use App\Modules\Rates\Zone;

/** Money that follows a shipment. Test shipments never reach the ledger. */
final class Freight
{
    /** The quoted price is an estimate until the courier's bill arrives. */
    public static function estimate(Shipment $s): void
    {
        $q = $s->rateQuote;
        if ($s->is_test || ! $q) {
            return;
        }
        $parts = [$s->direction === 'reverse' ? 'reverse_freight' : 'freight' => $q->freight_minor, 'cod_fee' => $q->cod_fee_minor, 'handling' => $q->surcharge_minor, 'tax' => $q->tax_minor];
        $net = $q->total_minor - $q->tax_minor;
        $j = Ledger::post("freight-estimate:{$s->id}", 'freight_estimate', ['5100' => $net, '1400' => $q->tax_minor, '2110' => -$q->total_minor], 'shipments', $s->id, $q->currency, $s->number);
        foreach (array_filter($parts) as $type => $amount) {
            ShipmentCharge::create(['shipment_id' => $s->id, 'stage' => 'booked', 'type' => $type, 'amount_minor' => $amount, 'currency' => $q->currency, 'journal_id' => $j?->id]);
        }
    }

    public static function cancelEstimate(Shipment $s): void
    {
        if (Ledger::reverse("freight-estimate:{$s->id}", 'Shipment cancelled')) {
            foreach (ShipmentCharge::where('shipment_id', $s->id)->where('stage', 'booked')->get() as $c) {
                ShipmentCharge::create(['shipment_id' => $s->id, 'stage' => 'booked', 'type' => $c->type, 'amount_minor' => -$c->amount_minor, 'currency' => $c->currency]);
            }
        }
    }

    public static function rtoEstimate(Shipment $s): void
    {
        $card = $s->is_test || ! $s->courier_service_id ? null : CardPricer::active($s->courier_service_id);
        if (! $card) {
            return;
        }
        $a = $s->order->orderAddresses()->where('type', 'shipping')->first();
        $to = (string) $a?->postal_code;
        $p = CardPricer::price($card, Zone::of(Warehouse::findOrFail($s->warehouse_id)->postal_code, $to, $a?->country ?? 'IN'), 'rto', $s->chargeable_weight_g ?? (int) $s->packages()->sum('weight_g'), 0, Zone::remote($to));
        if ($p) {
            Ledger::post("rto-estimate:{$s->id}", 'freight_estimate', ['5100' => $p['total_minor'] - $p['tax_minor'], '1400' => $p['tax_minor'], '2110' => -$p['total_minor']], 'shipments', $s->id, $card->currency, "RTO {$s->number}");
            ShipmentCharge::create(['shipment_id' => $s->id, 'stage' => 'booked', 'type' => 'rto_freight', 'amount_minor' => $p['total_minor'], 'currency' => $card->currency]);
            Prepaid::rto($s, $p['total_minor'], $card->currency);
            RtoRecord::where('shipment_id', $s->id)->update(['rto_charge_minor' => $p['total_minor']]);
        }
    }

    public static function codExpected(Shipment $s): void
    {
        if (! $s->is_test && $s->cod_amount_minor > 0) {
            Ledger::post("cod-expected:{$s->id}", 'cod_expected', ['1100' => $s->cod_amount_minor, '4100' => -$s->cod_amount_minor], 'shipments', $s->id, $s->currency, $s->number);
        }
    }
}
