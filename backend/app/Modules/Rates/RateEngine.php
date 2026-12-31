<?php

namespace App\Modules\Rates;

use App\Models\CourierPerformanceDaily;
use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\RateQuote;
use App\Models\RateRequest;
use App\Modules\Connectors\Registry;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Prepaid\Rules;
use App\Support\Actor;
use App\Support\Settings;

/** Asks every connected courier and every contract for a price, then ranks the answers. */
final class RateEngine
{
    /** Pieces with a known record count from this many shipments. */
    private const ENOUGH = 20;

    public static function volumetric(array $p, int $divisor): int
    {
        // mm³ / divisor = grams, because the divisor is in cm³ per kilogram.
        return (int) ceil($p['length_mm'] * $p['width_mm'] * $p['height_mm'] / $divisor);
    }

    public static function chargeable(array $packages, int $divisor): int
    {
        return array_sum(array_map(fn ($p) => max($p['weight_g'], self::volumetric($p, $divisor)), $packages));
    }

    /**
     * @param  array  $q  {from, to, packages, payment_method, cod_minor, value_minor, currency, direction, to_country?, order_id?, shipment?}
     * @param  callable(CourierService): ?array|null  $payload  builds the full shipment for couriers that price only a full address
     */
    public static function compare(array $q, ?callable $payload = null): RateRequest
    {
        $actor = Actor::current();
        $actual = array_sum(array_column($q['packages'], 'weight_g'));
        $req = RateRequest::create(['order_id' => $q['order_id'] ?? null, 'origin_postal' => $q['from'], 'destination_postal' => $q['to'], 'destination_country' => $q['to_country'] ?? 'IN', 'actual_weight_g' => $actual,
            'volumetric_weight_g' => array_sum(array_map(fn ($p) => self::volumetric($p, 5000), $q['packages'])), 'payment_method' => $q['payment_method'], 'cod_amount_minor' => $q['cod_minor'], 'declared_value_minor' => $q['value_minor'], 'direction' => $q['direction'], 'requested_by' => $actor->type]);

        $accounts = IntegrationAccount::where('kind', 'courier')->where('status', 'active')->when($actor->type === 'api_client', fn ($x) => $x->where('environment', $actor->environment))->get();
        $services = CourierService::whereIn('integration_account_id', $accounts->pluck('id'))->where('is_enabled', true)->get();
        $abroad = ($q['to_country'] ?? 'IN') !== 'IN';
        $zone = Zone::of($q['from'], $q['to'], $q['to_country'] ?? 'IN');
        $remote = ! $abroad && Zone::remote($q['to']);
        $base = ['rate_request_id' => $req->id, 'currency' => $q['currency']];

        foreach ($accounts as $a) {
            $mine = $services->where('integration_account_id', $a->id);
            $fit = collect();
            $grams = [];
            foreach ($mine as $s) {
                if (! $abroad && $s->mode === 'international') {
                    continue;
                }
                $grams[$s->provider_service_code] = self::chargeable($q['packages'], $s->volumetric_divisor);
                $why = match (true) {
                    $abroad && $s->mode !== 'international' => 'This service delivers only inside India.',
                    $q['payment_method'] === 'cod' && $q['direction'] === 'forward' && ! $s->supports_cod => 'This service does not take COD.',
                    $q['direction'] === 'reverse' && ! $s->supports_reverse => 'This service does not take return pickups.',
                    count($q['packages']) > 1 && ! $s->supports_multi_package => 'This service takes one box for each shipment.',
                    $s->max_weight_g && $actual > $s->max_weight_g => 'The parcel is heavier than this service allows.',
                    default => null,
                };
                $why ? RateQuote::create($base + ['courier_service_id' => $s->id, 'source' => 'provider_api', 'status' => 'not_serviceable', 'error' => $why]) : $fit->push($s);
            }
            if ($fit->isEmpty()) {
                continue;
            }
            $r = Registry::safely($a, fn () => Registry::courier($a)->rates(['services' => $fit->pluck('provider_service_code')->all(), 'chargeable_g' => $grams, 'from' => $q['from'], 'to' => $q['to'], 'to_country' => $q['to_country'] ?? 'IN', 'payment_method' => $q['payment_method'], 'cod_minor' => $q['cod_minor'],
                'value_minor' => $q['value_minor'], 'direction' => $q['direction'], 'packages' => $q['packages'], 'shipment' => $payload ? $payload($fit->first()) : null]));
            $by = collect($r->data['quotes'] ?? [])->keyBy('service_code');
            foreach ($fit as $s) {
                $x = $by[$s->provider_service_code] ?? null;
                $g = $grams[$s->provider_service_code];
                $card = CardPricer::active($s->id);
                $c = $card ? CardPricer::price($card, $zone, $q['direction'], $g, $q['cod_minor'], $remote) : null;
                $blocked = ($x['status'] ?? null) === 'not_serviceable';
                if ($x && $x['status'] === 'quoted') {
                    RateQuote::create($base + ['courier_service_id' => $s->id, 'source' => 'provider_api', 'status' => 'quoted', 'chargeable_weight_g' => $x['chargeable_g'] ?? $g, 'freight_minor' => $x['freight_minor'], 'cod_fee_minor' => $x['cod_minor'], 'surcharge_minor' => $x['surcharge_minor'], 'tax_minor' => $x['tax_minor'],
                        'total_minor' => $x['total_minor'], 'eta_days' => $x['eta_days'] ?? null, 'provider_quote_ref' => $x['ref'] ?? null, 'expires_at' => now()->addMinutes(30)]);
                } elseif (! $c || $blocked) {
                    RateQuote::create($base + ['courier_service_id' => $s->id, 'source' => 'provider_api', 'status' => $blocked ? 'not_serviceable' : 'error', 'error' => $x['error'] ?? $r->message ?? 'No price came back.']);
                }
                // A contract price is not offered for a pincode the courier has just refused.
                if ($c && ! $blocked) {
                    RateQuote::create($base + ['courier_service_id' => $s->id, 'source' => 'rate_card', 'status' => 'quoted', 'chargeable_weight_g' => $g, 'freight_minor' => $c['freight_minor'], 'cod_fee_minor' => $c['cod_minor'], 'surcharge_minor' => $c['surcharge_minor'], 'tax_minor' => $c['tax_minor'],
                        'total_minor' => $c['total_minor'], 'currency' => $card->currency, 'eta_days' => $x['eta_days'] ?? null, 'expires_at' => now()->addDay()]);
                }
            }
        }
        self::score($req, $zone);

        return $req;
    }

    /** @return array{shipped: int, delivery_rate: ?float, rto_rate: ?float, days: ?float} */
    public static function record(string $serviceId, ?string $zone): array
    {
        foreach ($zone ? [$zone, null] : [null] as $z) {
            $p = CourierPerformanceDaily::where('courier_service_id', $serviceId)->where('stat_date', '>=', now()->subDays(90)->toDateString())->when($z, fn ($q) => $q->where('destination_zone', $z))
                ->selectRaw('coalesce(sum(shipped),0) as shipped, coalesce(sum(delivered),0) as delivered, coalesce(sum(rto),0) as rto, coalesce(sum(total_transit_hours),0) as hours')->toBase()->first();
            $done = $p->delivered + $p->rto;
            if ($done >= self::ENOUGH) {
                return ['shipped' => (int) $p->shipped, 'delivery_rate' => round($p->delivered / $done, 4), 'rto_rate' => round($p->rto / $done, 4), 'days' => $p->delivered ? round($p->hours / $p->delivered / 24, 1) : null];
            }
        }

        return ['shipped' => (int) $p->shipped, 'delivery_rate' => null, 'rto_rate' => null, 'days' => null];
    }

    private static function score(RateRequest $req, ?string $zone): void
    {
        // The provider's live price wins over the typed-in contract for the same service.
        $q = RateQuote::where('rate_request_id', $req->id)->where('status', 'quoted')->get()->sortBy(fn ($x) => $x->source === 'provider_api' ? 0 : 1)->unique('courier_service_id')->values();
        if ($q->isEmpty()) {
            return;
        }
        $w = Settings::get('score_weights');
        $sum = max(1, array_sum($w));
        $rec = $q->mapWithKeys(fn ($x) => [$x->id => self::record($x->courier_service_id, $zone)]);
        $eta = fn ($x) => $rec[$x->id]['days'] ?? $x->eta_days;
        $cheap = max(1, $q->min('total_minor'));
        $fast = $q->map($eta)->filter()->min();
        $scores = [];
        foreach ($q as $x) {
            $r = $rec[$x->id];
            $parts = ['cost' => $cheap / max(1, $x->total_minor), 'speed' => $eta($x) && $fast ? $fast / $eta($x) : 0.5, 'success' => $r['delivery_rate'] ?? 0.5, 'rto' => $r['rto_rate'] === null ? 0.5 : 1 - $r['rto_rate']];
            $scores[$x->id] = [round(100 * array_sum(array_map(fn ($k) => $parts[$k] * ($w[$k] ?? 0), array_keys($parts))) / $sum, 3), $parts, $r];
        }
        $top = array_keys($scores, max($scores), true);
        $best = $q->filter(fn ($x) => $rec[$x->id]['delivery_rate'] !== null)->sortByDesc(fn ($x) => $rec[$x->id]['delivery_rate'])->first();
        $fastest = $q->filter($eta)->sortBy($eta)->first();
        foreach ($q as $x) {
            [$score, $parts, $r] = $scores[$x->id];
            $labels = array_keys(array_filter(['recommended' => $x->id === $top[0], 'cheapest' => $x->total_minor === $q->min('total_minor'), 'fastest' => $fastest && $x->id === $fastest->id, 'best_performing' => $best && $x->id === $best->id]));
            $x->update(['score' => $score, 'score_detail' => ['parts' => array_map(fn ($v) => round($v, 3), $parts), 'record' => $r, 'labels' => $labels, 'zone' => $zone]]);
        }
    }

    public static function present(RateRequest $req): array
    {
        $services = CourierService::with('courier', 'integrationAccount')->whereIn('id', RateQuote::where('rate_request_id', $req->id)->select('courier_service_id'))->get()->keyBy('id');
        $wallet = Prepaid::summary();
        $rules = $wallet ? Rules::get() : null;
        $rank = ['quoted' => 0, 'not_serviceable' => 1, 'error' => 2];

        return ['id' => $req->id, 'actual_weight_g' => $req->actual_weight_g, 'volumetric_weight_g' => $req->volumetric_weight_g, 'zone' => Zone::of($req->origin_postal, $req->destination_postal, $req->destination_country), 'wallet' => $wallet,
            'quotes' => RateQuote::where('rate_request_id', $req->id)->get()->sortBy(fn ($x) => [$rank[$x->status], -(float) $x->score, $x->total_minor])->values()->map(function ($x) use ($services, $rules) {
                $s = $services[$x->courier_service_id];

                return $x->only('id', 'courier_service_id', 'source', 'status', 'chargeable_weight_g', 'freight_minor', 'cod_fee_minor', 'surcharge_minor', 'tax_minor', 'total_minor', 'currency', 'eta_days', 'expires_at', 'error') + [
                    'wallet_price_minor' => $rules && $x->status === 'quoted' && $x->currency === 'INR' && $s->integrationAccount->environment === 'live' ? Rules::price($rules, $x->total_minor)['total_minor'] : null,
                    'courier_name' => $s->courier?->name ?? $s->integrationAccount->label, 'account_label' => $s->integrationAccount->label, 'service_name' => $s->name, 'mode' => $s->mode, 'is_test' => $s->integrationAccount->environment === 'sandbox', 'score' => $x->score === null ? null : (float) $x->score,
                    'delivery_success_rate' => $x->score_detail['record']['delivery_rate'] ?? null, 'rto_rate' => $x->score_detail['record']['rto_rate'] ?? null, 'shipped_90d' => $x->score_detail['record']['shipped'] ?? 0, 'labels' => $x->score_detail['labels'] ?? []];
            })];
    }
}
