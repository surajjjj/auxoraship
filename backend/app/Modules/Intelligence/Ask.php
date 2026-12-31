<?php

namespace App\Modules\Intelligence;

use App\Support\Problem;
use App\Support\Settings;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Answers plain questions in English, Hindi or a mix. It recognises words and builds a fixed, safe query.
 * No text from the question ever becomes SQL, and the answer shows which query was used.
 */
final class Ask
{
    private const METRICS = [
        'rto_rate' => ['/rto\s*(rate|percent|%|dar)|return to origin rate|आरटीओ.*(दर|प्रतिशत|%)/u', 'RTO rate'], 'delivery_rate' => ['/delivery\s*(rate|percent|success|%)|success rate|डिलीवरी.*(दर|प्रतिशत)/u', 'Delivery rate'],
        'ndr' => ['/\bndr\b|failed deliver|undeliver|एनडीआर|डिलीवर नहीं/u', 'Failed deliveries'], 'rto' => ['/\brto\b|return(ed)? to origin|came back|आरटीओ|वापस/u', 'RTO parcels'],
        'cod_due' => ['/cod.*(due|pending|baki|baaki|remain|बाकी|बकाया)|(due|pending|baki|baaki|बाकी|बकाया).*cod|सीओडी.*(बाकी|बकाया)/u', 'COD not paid yet'],
        'freight' => ['/freight|shipping cost|courier cost|shipping charge|kharch|खर्च|भाड़ा|ढुलाई/u', 'Shipping cost'], 'delivered' => ['/deliver|डिलीवर/u', 'Delivered parcels'],
        'sales' => ['/sale|revenue|order value|kamai|बिक्री|कमाई/u', 'Order value'], 'shipments' => ['/shipment|parcel|dispatch|shipped|booking|पार्सल|शिपमेंट/u', 'Shipments'], 'orders' => ['/order|ऑर्डर/u', 'Orders'],
    ];

    private const GROUPS = [
        'courier' => '/courier|carrier|delhivery|shadowfax|ekart|amazon|कूरियर|कोरियर/u', 'state' => '/state|rajya|राज्य/u', 'city' => '/cit(y|ies)|shahar|sheher|शहर/u', 'pincode' => '/pin\s?code|पिनकोड/u', 'channel' => '/store|channel|website|shopify|woocommerce|स्टोर/u',
        'payment' => '/payment|cod (vs|or|aur) prepaid|prepaid|भुगतान/u', 'day' => '/daily|per day|day by day|each day|roz|har din|रोज|हर दिन/u', 'reason' => '/reason|why|kyo|kyu|kyun|कारण|क्यों/u',
    ];

    public static function answer(string $q): array
    {
        $t = mb_strtolower($q);
        $metric = null;
        foreach (self::METRICS as $m => [$re]) {
            if (preg_match($re, $t)) {
                $metric = $m;
                break;
            }
        }
        if (! $metric) {
            throw Problem::invalid('question', 'I did not understand that. Try: "RTO rate by courier last 30 days", "COD due by courier" or "orders per day this month".', 'not_understood');
        }
        $group = null;
        foreach (self::GROUPS as $g => $re) {
            if (preg_match($re, $t) && ! ($g === 'reason' && $metric !== 'ndr')) {
                $group = $g;
                break;
            }
        }
        [$from, $to, $label] = self::period($t);
        $rows = self::query($metric, $group, $from, $to);
        $money = in_array($metric, ['cod_due', 'freight', 'sales'], true);
        $rate = in_array($metric, ['rto_rate', 'delivery_rate'], true);
        $show = fn ($v) => $v === null ? 'no data' : ($money ? '₹'.number_format($v / 100, 2) : ($rate ? round($v * 100, 1).'%' : number_format((int) $v)));
        $name = self::METRICS[$metric][1];
        $period = $metric === 'cod_due' ? 'now' : $label;
        $answer = $group ? ($rows ? "$name by $group, $period. Highest: {$rows[0]['name']} with {$show($rows[0]['value'])}." : "$name by $group, $period: there is no data yet.") : "$name, $period: {$show($rows[0]['value'] ?? null)}.";

        return ['answer' => $answer, 'metric_query' => ['metric' => $metric, 'group_by' => $group, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'unit' => $money ? 'minor' : ($rate ? 'ratio' : 'count')], 'rows' => $rows, 'as_of' => now()->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array{CarbonImmutable, CarbonImmutable, string} */
    private static function period(string $t): array
    {
        $now = CarbonImmutable::now(Settings::timezone());

        return match (true) {
            (bool) preg_match('/yesterday|kal\b|(बीता|कल)/u', $t) => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay(), 'yesterday'],
            (bool) preg_match('/today|aaj|आज/u', $t) => [$now->startOfDay(), $now, 'today'],
            (bool) preg_match('/last month|pichh?le mahine|पिछले महीने/u', $t) => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth(), 'last month'],
            (bool) preg_match('/this month|is mahine|इस महीने/u', $t) => [$now->startOfMonth(), $now, 'this month'],
            (bool) preg_match('/(\d{1,3})\s*(day|din|दिन)/u', $t, $m) => [$now->subDays((int) $m[1])->startOfDay(), $now, "last $m[1] days"],
            (bool) preg_match('/week|hafte|हफ्ते|सप्ताह/u', $t) => [$now->subDays(7)->startOfDay(), $now, 'last 7 days'],
            default => [$now->subDays(30)->startOfDay(), $now, 'last 30 days'],
        };
    }

    private static function query(string $metric, ?string $group, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tenant = Tenancy::require();
        $tz = Settings::timezone();
        $orders = in_array($metric, ['orders', 'sales'], true);
        $q = $orders ? DB::table('orders as o')->where('o.tenant_id', $tenant)->where('o.status', '!=', 'cancelled')->whereBetween('o.placed_at', [$from->utc(), $to->utc()])
            : DB::table('shipments as s')->join('orders as o', 'o.id', '=', 's.order_id')->where('s.tenant_id', $tenant)->where('s.is_test', false)->where('s.direction', 'forward')->whereNotNull('s.provider_confirmed_at');
        if (! $orders && $metric !== 'cod_due') {
            $q->whereBetween('s.provider_confirmed_at', [$from->utc(), $to->utc()])->where('s.status', '!=', 'cancelled');
        }
        $value = match ($metric) {
            'orders', 'shipments', 'delivered', 'rto', 'ndr' => 'count(*)', 'sales' => 'sum(o.total_minor)', 'cod_due' => 'sum(s.cod_amount_minor)', 'freight' => 'sum((select sum(c.amount_minor) from shipment_charges c where c.shipment_id = s.id and c.stage = \'booked\'))',
            'rto_rate' => "avg(case when s.status = 'delivered' then 0.0 else 1.0 end)", 'delivery_rate' => "avg(case when s.status = 'delivered' then 1.0 else 0.0 end)",
        };
        match ($metric) {
            'delivered' => $q->where('s.status', 'delivered'), 'rto' => $q->whereIn('s.status', ['rto_initiated', 'rto_in_transit', 'rto_delivered']), 'ndr' => $q->join('ndr_cases as n', 'n.shipment_id', '=', 's.id'),
            'rto_rate', 'delivery_rate' => $q->whereIn('s.status', ['delivered', 'rto_initiated', 'rto_in_transit', 'rto_delivered']),
            'cod_due' => $q->where('s.status', 'delivered')->where('s.cod_amount_minor', '>', 0)->whereNotExists(fn ($x) => $x->from('cod_remittance_lines as l')->whereColumn('l.shipment_id', 's.id')), default => null,
        };
        if ($group === 'courier' && $orders) {
            $group = null;
        }
        $by = match ($group) {
            'courier' => tap("coalesce(c.name, 'Unknown')", fn () => $q->leftJoin('courier_services as cs', 'cs.id', '=', 's.courier_service_id')->leftJoin('couriers as c', 'c.id', '=', 'cs.courier_id')),
            'state', 'city', 'pincode' => tap('coalesce(initcap(a.'.['state' => 'state', 'city' => 'city', 'pincode' => 'postal_code'][$group]."), 'Unknown')", fn () => $q->leftJoin('order_addresses as a', fn ($j) => $j->on('a.order_id', '=', 'o.id')->where('a.type', 'shipping'))),
            'channel' => tap('ch.name', fn () => $q->join('sales_channels as ch', 'ch.id', '=', 'o.sales_channel_id')), 'payment' => 'o.payment_method', 'reason' => 'n.reason',
            'day' => 'to_char(('.($orders ? 'o.placed_at' : 's.provider_confirmed_at').") at time zone '".str_replace("'", '', $tz)."', 'YYYY-MM-DD')", default => null,
        };
        if (! $by) {
            return [['name' => 'Total', 'value' => ($v = $q->selectRaw("$value as v")->value('v')) === null ? null : (float) $v]];
        }

        return $q->groupByRaw('1')->selectRaw("$by as name, $value as v, count(*) as n")->orderByRaw($group === 'day' ? '1' : '2 desc nulls last')->limit(60)->get()->map(fn ($r) => ['name' => (string) $r->name, 'value' => (float) $r->v, 'count' => (int) $r->n])->all();
    }
}
