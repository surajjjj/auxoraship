<?php

namespace App\Modules\Intelligence;

use App\Models\AiPrediction;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\Shipment;
use App\Models\ShipmentCharge;
use App\Modules\Orders\AddressCheck;
use App\Modules\Orders\OrderService;
use App\Modules\Rates\RateEngine;
use App\Modules\Rates\Zone;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Scores made from fixed rules and the seller's own history. Every score lists its reasons.
 * They only advise. Nothing is held, booked or cancelled unless the seller switched that on.
 */
final class Scorer
{
    public const VERSION = 'rules-v1';

    private static function save(string $type, string $on, string $id, float $score, array $reasons, array $features): AiPrediction
    {
        $score = max(0, min(1, round($score, 4)));

        return AiPrediction::create(['type' => $type, 'subject_type' => $on, 'subject_id' => $id, 'model_version' => self::VERSION, 'score' => $score, 'label' => $score >= 0.7 ? 'high' : ($score >= 0.4 ? 'medium' : 'low'), 'reasons' => $reasons ?: ['Nothing unusual was found.'], 'feature_snapshot' => $features]);
    }

    public static function order(Order $o): void
    {
        $a = $o->orderAddresses()->where('type', 'shipping')->first();
        if (! $a || $o->status === 'cancelled') {
            return;
        }
        $c = $o->customer;
        $check = AddressCheck::assess($a->toArray());
        $area = self::area((string) $a->postal_code);
        $cod = $o->cod_amount_minor > 0;

        $x = $cod ? 0.22 : 0.06;
        $why = [];
        $add = function (bool $when, float $n, string $text) use (&$x, &$why) {
            if ($when) {
                $x += $n;
                $why[] = $text;
            }
        };
        $add($cod, 0, 'Payment is cash on delivery.');
        if ($area['done'] >= 10) {
            $x += ($area['rate'] - 0.2) * 0.8;
            $why[] = sprintf('%d%% of your last %d parcels to this area came back.', round($area['rate'] * 100), $area['done']);
        }
        if ($c) {
            $sent = max(1, $c->order_count - 1);
            $add($c->rto_count > 0, min(0.45, 0.18 * $c->rto_count + 0.2 * min(1, $c->rto_count / $sent)), "This buyer has sent back {$c->rto_count} parcels before.");
            $add($c->rto_count === 0 && $c->order_count >= 3, -0.12, 'This buyer has ordered before without a return.');
        }
        $add($check['quality'] === 'invalid', 0.2, 'The address or phone number is not valid.');
        $add($check['quality'] === 'warning', 0.1, $check['issues'][0]['message'] ?? 'The address needs a check.');
        $add($cod && $o->cod_amount_minor >= 500000, 0.08, 'The COD amount is high.');
        $risk = self::save('rto_risk', 'orders', $o->id, $x, $why, ['cod' => $cod, 'area_done' => $area['done'], 'area_rate' => $area['rate'], 'buyer_orders' => $c?->order_count, 'buyer_rto' => $c?->rto_count, 'address' => $check['quality']]);

        $bad = $check['issues'];
        self::save('address_anomaly', 'orders', $o->id, $check['quality'] === 'invalid' ? 0.9 : ($bad ? 0.35 + 0.15 * count($bad) : 0.05), array_column($bad, 'message'), ['quality' => $check['quality'], 'fields' => array_column($bad, 'field')]);

        if ($cod) {
            $y = 0.05;
            $signs = [];
            $sign = function (bool $when, float $n, string $text) use (&$y, &$signs) {
                if ($when) {
                    $y += $n;
                    $signs[] = $text;
                }
            };
            $sameDay = $c ? Order::where('customer_id', $c->id)->where('cod_amount_minor', '>', 0)->where('placed_at', '>', $o->placed_at->subDay())->where('placed_at', '<=', $o->placed_at)->count() : 0;
            $names = $c ? OrderAddress::whereIn('order_id', Order::where('customer_id', $c->id)->select('id'))->where('type', 'shipping')->distinct()->count('name') : 0;
            $sign((bool) $c?->is_blocked, 0.8, 'You blocked this buyer.');
            $sign($sameDay >= 3, 0.35, "$sameDay COD orders from this phone in one day.");
            $sign($names >= 3, 0.2, "$names different names use this phone number.");
            $sign($c !== null && $c->rto_count >= 2, 0.25, "{$c?->rto_count} parcels were refused before.");
            $sign((bool) collect($bad)->first(fn ($i) => str_contains($i['message'], 'made up')), 0.3, 'The address looks made up.');
            $sign($c === null, 0.25, 'There is no valid phone number.');
            self::save('cod_fraud', 'orders', $o->id, $y, $signs, ['same_day' => $sameDay, 'names' => $names]);
            if (Settings::get('hold_risky_cod') && Settings::get('cod_confirm.mode') === 'off' && $risk->score >= (float) Settings::get('risky_cod_score') && in_array($o->status, ['new', 'ready'], true)) {
                OrderService::hold($o, 'RTO risk is high: '.($why[1] ?? $why[0]), 'risk score');
            }
        }
    }

    /** History for the pincode, or for its first three digits when there is little. */
    private static function area(string $pin): array
    {
        foreach ([$pin, substr($pin, 0, 3)] as $p) {
            if (strlen($p) < 3) {
                break;
            }
            $r = DB::table('shipments as s')->join('order_addresses as a', fn ($j) => $j->on('a.order_id', '=', 's.order_id')->where('a.type', 'shipping'))->where('s.tenant_id', Tenancy::require())->where('s.is_test', false)->where('s.direction', 'forward')->where('s.created_at', '>', now()->subDays(180))
                ->where('a.postal_code', 'like', $p.'%')->whereIn('s.status', ['delivered', 'rto_initiated', 'rto_in_transit', 'rto_delivered'])->selectRaw("count(*) as n, count(*) filter (where s.status <> 'delivered') as back")->first();
            if ($r->n >= 10) {
                return ['done' => (int) $r->n, 'rate' => round($r->back / $r->n, 3)];
            }
        }

        return ['done' => (int) ($r->n ?? 0), 'rate' => 0.0];
    }

    public static function shipment(Shipment $s): void
    {
        if ($s->is_test || ! $s->courier_service_id || $s->direction !== 'forward') {
            return;
        }
        $a = $s->order->orderAddresses()->where('type', 'shipping')->first();
        $to = (string) $a?->postal_code;
        $zone = Zone::of($s->warehouse->postal_code, $to, $a?->country ?? 'IN');
        $r = RateEngine::record($s->courier_service_id, $zone);
        if ($r['days'] !== null && $s->promised_delivery_on) {
            $promised = max(1, (int) round($s->created_at->diffInDays($s->promised_delivery_on, false)));
            $late = $r['days'] / $promised;
            self::save('delay', 'shipments', $s->id, min(0.95, max(0.05, ($late - 0.6) * 0.9)), [sprintf('This courier usually takes %.1f days to this zone; the promise is %d days.', $r['days'], $promised)], ['usual_days' => $r['days'], 'promised_days' => $promised]);
        }
        $cost = (int) ShipmentCharge::where('shipment_id', $s->id)->where('stage', 'booked')->sum('amount_minor');
        $g = max(1, (int) $s->chargeable_weight_g);
        $avg = DB::table('shipments as s')->join('shipment_charges as c', fn ($j) => $j->on('c.shipment_id', '=', 's.id')->where('c.stage', 'booked'))->where('s.tenant_id', Tenancy::require())->where('s.courier_service_id', $s->courier_service_id)->where('s.payment_method', $s->payment_method)->where('s.id', '!=', $s->id)
            ->where('s.is_test', false)->whereBetween('s.chargeable_weight_g', [(int) ($g * 0.8), (int) ($g * 1.2) + 1])->where('s.created_at', '>', now()->subDays(60))->selectRaw('count(distinct s.id) as n, sum(c.amount_minor) as t')->first();
        if ($cost > 0 && $avg->n >= 10) {
            $usual = $avg->t / $avg->n;
            $ratio = $cost / max(1, $usual);
            self::save('cost_anomaly', 'shipments', $s->id, min(1, max(0, ($ratio - 1) * 1.4)), $ratio > 1.25 ? [sprintf('This costs ₹%.0f; parcels of this weight usually cost ₹%.0f.', $cost / 100, $usual / 100)] : [], ['cost_minor' => $cost, 'usual_minor' => (int) $usual, 'sample' => (int) $avg->n]);
        }
    }

    /** Buyers who send parcels back again and again. */
    public static function repeatReturners(int $limit = 50)
    {
        return Customer::where('rto_count', '>=', 2)->orderByDesc('rto_count')->limit($limit)->get(['id', 'name', 'order_count', 'rto_count', 'is_blocked']);
    }
}
