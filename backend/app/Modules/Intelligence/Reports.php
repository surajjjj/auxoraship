<?php

namespace App\Modules\Intelligence;

use App\Models\ReportExport;
use App\Modules\Files\Sheet;
use App\Support\Phone;
use App\Support\Problem;
use App\Support\Settings;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class Reports
{
    /** type => [name, module that must be readable] */
    public const TYPES = [
        'orders' => ['Orders', 'orders'], 'shipments' => ['Shipments', 'shipments'], 'courier_performance' => ['Courier performance', 'analytics'], 'ndr' => ['Failed deliveries (NDR)', 'ndr'], 'rto' => ['RTO', 'ndr'], 'returns' => ['Returns and reasons', 'returns'],
        'cod' => ['COD: due and paid', 'finance'], 'freight' => ['Shipping cost: quoted and billed', 'finance'], 'ledger' => ['Ledger', 'finance'], 'gst' => ['GST invoices', 'finance'], 'inventory' => ['Stock', 'inventory'], 'movements' => ['Stock movements', 'inventory'], 'warehouse' => ['Warehouse performance', 'inventory'],
    ];

    public static function couriers(int $days): array
    {
        return array_map(fn ($r) => (array) $r, DB::select("select coalesce(c.name, a.label) as courier, count(*) as shipped, count(*) filter (where s.status='delivered') as delivered, count(*) filter (where s.status like 'rto%') as rto,
            count(*) filter (where exists (select 1 from ndr_cases n where n.shipment_id=s.id)) as ndr, round((avg(extract(epoch from s.delivered_at - s.picked_up_at)/86400) filter (where s.status='delivered'))::numeric,1)::float as days,
            round((count(*) filter (where s.status='delivered'))::numeric / nullif(count(*) filter (where s.status='delivered' or s.status like 'rto%'),0),4)::float as delivery_rate
            from shipments s join courier_services cs on cs.id=s.courier_service_id join integration_accounts a on a.id=cs.integration_account_id left join couriers c on c.id=cs.courier_id
            where s.tenant_id=? and not s.is_test and s.direction='forward' and s.provider_confirmed_at >= ? and s.status<>'cancelled' group by 1 order by 2 desc", [Tenancy::require(), now()->subDays($days)]));
    }

    /** The last 30 days next to the 30 days before, and where the line points. A forecast needs 30 finished parcels in both. */
    public static function forecast(): array
    {
        $rows = DB::select("select coalesce(c.name, a.label) as courier, count(*) filter (where s.provider_confirmed_at >= now() - interval '30 days') as n1, count(*) filter (where s.provider_confirmed_at < now() - interval '30 days') as n0,
            avg((s.status='delivered')::int) filter (where s.provider_confirmed_at >= now() - interval '30 days') as r1, avg((s.status='delivered')::int) filter (where s.provider_confirmed_at < now() - interval '30 days') as r0
            from shipments s join courier_services cs on cs.id=s.courier_service_id join integration_accounts a on a.id=cs.integration_account_id left join couriers c on c.id=cs.courier_id
            where s.tenant_id=? and not s.is_test and s.direction='forward' and s.provider_confirmed_at >= now() - interval '60 days' and (s.status='delivered' or s.status like 'rto%') group by 1 order by 1", [Tenancy::require()]);

        return array_map(function ($r) {
            $ok = $r->n1 >= 30 && $r->n0 >= 30;

            return ['courier' => $r->courier, 'now' => $r->r1 === null ? null : round((float) $r->r1, 4), 'before' => $r->r0 === null ? null : round((float) $r->r0, 4), 'finished' => (int) $r->n1, 'forecast' => $ok ? round(max(0, min(1, (float) $r->r1 + ((float) $r->r1 - (float) $r->r0) * 0.5)), 4) : null,
                'note' => $ok ? 'Half of the last change is carried forward.' : 'Not enough finished parcels for a forecast yet.'];
        }, $rows);
    }

    /** @return array{Builder, array<string, callable|string>} the query and heading => column */
    private static function build(string $type, array $f): array
    {
        $t = Tenancy::require();
        $tz = Settings::timezone();
        $from = CarbonImmutable::parse($f['from'] ?? '-30 days', $tz)->startOfDay()->utc();
        $to = CarbonImmutable::parse($f['to'] ?? 'now', $tz)->endOfDay()->utc();
        $m = fn (string $c) => fn ($r) => $r->$c === null ? '' : number_format($r->$c / 100, 2, '.', '');
        $d = fn (string $c) => fn ($r) => $r->$c ? CarbonImmutable::parse($r->$c)->setTimezone($tz)->format('Y-m-d H:i') : '';
        $in = fn (Builder $q, string $col, string $key) => empty($f[$key]) ? $q : $q->whereIn($col, is_array($f[$key]) ? $f[$key] : explode(',', $f[$key]));
        $ship = fn () => DB::table('shipments as s')->where('s.tenant_id', $t)->where('s.is_test', false)->join('orders as o', 'o.id', '=', 's.order_id')->leftJoin('order_addresses as a', fn ($j) => $j->on('a.order_id', '=', 'o.id')->where('a.type', 'shipping'))
            ->leftJoin('courier_services as cs', 'cs.id', '=', 's.courier_service_id')->leftJoin('integration_accounts as ia', 'ia.id', '=', 'cs.integration_account_id')->leftJoin('couriers as c', 'c.id', '=', 'cs.courier_id')->leftJoin('awbs as w', fn ($j) => $j->on('w.shipment_id', '=', 's.id')->where('w.is_primary', true)->where('w.status', 'assigned'));
        $courier = DB::raw('coalesce(c.name, ia.label) as courier');

        return match ($type) {
            'orders' => [$in(DB::table('orders as o')->where('o.tenant_id', $t)->whereBetween('o.placed_at', [$from, $to])->join('sales_channels as ch', 'ch.id', '=', 'o.sales_channel_id')->leftJoin('order_addresses as a', fn ($j) => $j->on('a.order_id', '=', 'o.id')->where('a.type', 'shipping')), 'o.status', 'status')->orderBy('o.placed_at')->orderBy('o.id')
                ->select('o.*', 'ch.name as channel', 'a.name as buyer', 'a.phone_e164', 'a.line1', 'a.line2', 'a.city', 'a.state', 'a.postal_code'),
                ['Order' => 'order_number', 'Date' => $d('placed_at'), 'Store' => 'channel', 'Status' => 'status', 'Payment' => 'payment_method', 'Total' => $m('total_minor'), 'COD' => $m('cod_amount_minor'), 'Buyer' => 'buyer', 'Phone' => 'phone_e164', 'Address' => fn ($r) => trim("$r->line1 $r->line2"), 'City' => 'city', 'State' => 'state', 'Pincode' => 'postal_code']],
            'shipments' => [$in($ship()->whereBetween('s.created_at', [$from, $to]), 's.status', 'status')->orderBy('s.created_at')->orderBy('s.id')->select('s.*', 'o.order_number', 'a.city', 'a.state', 'a.postal_code', 'w.awb_number', 'cs.name as service', $courier),
                ['Shipment' => 'number', 'Order' => 'order_number', 'AWB' => 'awb_number', 'Courier' => 'courier', 'Service' => 'service', 'Direction' => 'direction', 'Status' => 'status', 'COD' => $m('cod_amount_minor'), 'Weight g' => 'chargeable_weight_g', 'City' => 'city', 'State' => 'state', 'Pincode' => 'postal_code', 'Booked' => $d('provider_confirmed_at'), 'Picked up' => $d('picked_up_at'), 'Delivered' => $d('delivered_at')]],
            'ndr' => [$ship()->join('ndr_cases as n', 'n.shipment_id', '=', 's.id')->whereBetween('n.created_at', [$from, $to])->orderBy('n.created_at')->select('n.*', 's.number', 'o.order_number', 'w.awb_number', 'a.city', 'a.postal_code', $courier),
                ['Case' => 'case_number', 'Shipment' => 'number', 'Order' => 'order_number', 'AWB' => 'awb_number', 'Courier' => 'courier', 'Reason' => 'reason', 'Courier remark' => 'provider_reason', 'Attempts' => 'attempt_count', 'Status' => 'status', 'City' => 'city', 'Pincode' => 'postal_code', 'Opened' => $d('created_at'), 'Closed' => $d('resolved_at')]],
            'rto' => [$ship()->join('rto_records as n', 'n.shipment_id', '=', 's.id')->whereBetween('n.initiated_at', [$from, $to])->orderBy('n.initiated_at')->select('n.*', 's.number', 's.cod_amount_minor', 'o.order_number', 'w.awb_number', 'a.city', 'a.postal_code', $courier),
                ['Shipment' => 'number', 'Order' => 'order_number', 'AWB' => 'awb_number', 'Courier' => 'courier', 'Reason' => 'reason', 'COD' => $m('cod_amount_minor'), 'RTO charge' => $m('rto_charge_minor'), 'City' => 'city', 'Pincode' => 'postal_code', 'Started' => $d('initiated_at'), 'Back on' => $d('delivered_at'), 'Stock' => 'stock_result']],
            'returns' => [DB::table('return_items as i')->where('i.tenant_id', $t)->join('returns as r', 'r.id', '=', 'i.return_id')->join('orders as o', 'o.id', '=', 'r.order_id')->join('order_items as oi', 'oi.id', '=', 'i.order_item_id')->whereBetween('r.created_at', [$from, $to])->orderBy('r.created_at')->select('r.number', 'r.type', 'r.status', 'r.refund_status', 'r.created_at', 'o.order_number', 'oi.name', 'i.quantity', 'i.reason_code', 'i.reason_text'),
                ['Return' => 'number', 'Order' => 'order_number', 'Type' => 'type', 'Status' => 'status', 'Refund' => 'refund_status', 'Product' => 'name', 'Quantity' => 'quantity', 'Reason' => 'reason_code', 'Note' => 'reason_text', 'Date' => $d('created_at')]],
            'cod' => [$ship()->where('s.cod_amount_minor', '>', 0)->where('s.status', 'delivered')->whereBetween('s.delivered_at', [$from, $to])->orderBy('s.delivered_at')->select('s.number', 's.cod_amount_minor', 's.delivered_at', 'o.order_number', 'w.awb_number', $courier)->selectRaw("(select sum(l.remitted_minor) from cod_remittance_lines l where l.shipment_id = s.id and l.match_status <> 'duplicate') as paid"),
                ['Shipment' => 'number', 'Order' => 'order_number', 'AWB' => 'awb_number', 'Courier' => 'courier', 'Delivered' => $d('delivered_at'), 'COD' => $m('cod_amount_minor'), 'Paid' => $m('paid'), 'Still due' => fn ($r) => number_format(($r->cod_amount_minor - (int) $r->paid) / 100, 2, '.', '')]],
            'freight' => [$ship()->whereNotNull('s.provider_confirmed_at')->whereBetween('s.provider_confirmed_at', [$from, $to])->orderBy('s.provider_confirmed_at')->select('s.number', 's.status', 's.chargeable_weight_g', 'o.order_number', 'w.awb_number', $courier)->selectRaw("(select sum(x.amount_minor) from shipment_charges x where x.shipment_id = s.id and x.stage='booked') as quoted, (select sum(x.amount_minor) from shipment_charges x where x.shipment_id = s.id and x.stage='billed') as billed"),
                ['Shipment' => 'number', 'Order' => 'order_number', 'AWB' => 'awb_number', 'Courier' => 'courier', 'Status' => 'status', 'Weight g' => 'chargeable_weight_g', 'Quoted' => $m('quoted'), 'Billed' => $m('billed'), 'Difference' => fn ($r) => $r->billed === null ? '' : number_format(($r->billed - (int) $r->quoted) / 100, 2, '.', '')]],
            'ledger' => [DB::table('ledger_entries as e')->where('e.tenant_id', $t)->join('ledger_journals as j', 'j.id', '=', 'e.journal_id')->join('ledger_accounts as a', 'a.id', '=', 'e.account_id')->whereBetween('j.occurred_at', [$from, $to])->orderBy('j.occurred_at')->orderBy('j.id')->select('j.occurred_at', 'j.type', 'j.memo', 'j.posting_key', 'a.code', 'a.name', 'e.amount_minor'),
                ['Date' => $d('occurred_at'), 'Type' => 'type', 'Account' => 'code', 'Account name' => 'name', 'Debit' => fn ($r) => $r->amount_minor > 0 ? number_format($r->amount_minor / 100, 2, '.', '') : '', 'Credit' => fn ($r) => $r->amount_minor < 0 ? number_format(-$r->amount_minor / 100, 2, '.', '') : '', 'Note' => 'memo', 'Key' => 'posting_key']],
            'gst' => [DB::table('invoices as i')->where('i.tenant_id', $t)->leftJoin('orders as o', 'o.id', '=', 'i.order_id')->whereBetween('i.issued_on', [$from->setTimezone($tz)->toDateString(), $to->setTimezone($tz)->toDateString()])->orderBy('i.issued_on')->orderBy('i.number')->select('i.*', 'o.order_number'),
                ['Number' => 'number', 'Type' => 'type', 'Date' => 'issued_on', 'Order' => 'order_number', 'Place of supply' => 'place_of_supply', 'Taxable' => $m('taxable_minor'), 'CGST' => $m('cgst_minor'), 'SGST' => $m('sgst_minor'), 'IGST' => $m('igst_minor'), 'Total' => $m('total_minor'), 'Status' => 'status']],
            'inventory' => [DB::table('inventory_levels as l')->where('l.tenant_id', $t)->join('skus as k', 'k.id', '=', 'l.sku_id')->join('products as p', 'p.id', '=', 'k.product_id')->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')->join('locations as b', 'b.id', '=', 'l.location_id')->orderBy('k.code')->select('l.*', 'k.code', 'p.name', 'w.code as warehouse', 'b.code as bin'),
                ['SKU' => 'code', 'Product' => 'name', 'Warehouse' => 'warehouse', 'Bin' => 'bin', 'On hand' => 'on_hand', 'Reserved' => 'reserved', 'Free' => fn ($r) => $r->on_hand - $r->reserved, 'Damaged' => 'damaged']],
            'movements' => [DB::table('inventory_movements as v')->where('v.tenant_id', $t)->join('skus as k', 'k.id', '=', 'v.sku_id')->join('locations as b', 'b.id', '=', 'v.location_id')->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')->whereBetween('v.created_at', [$from, $to])->orderBy('v.created_at')->select('v.*', 'k.code', 'w.code as warehouse', 'b.code as bin'),
                ['Date' => $d('created_at'), 'SKU' => 'code', 'Warehouse' => 'warehouse', 'Bin' => 'bin', 'Change' => 'quantity', 'Reason' => 'reason']],
            'warehouse' => [DB::table('shipments as s')->where('s.tenant_id', $t)->where('s.is_test', false)->where('s.direction', 'forward')->whereBetween('s.provider_confirmed_at', [$from, $to])->join('warehouses as w', 'w.id', '=', 's.warehouse_id')->groupBy('w.code', 'w.name')->orderBy('w.code')
                ->selectRaw("w.code, w.name, count(*) as booked, count(s.picked_up_at) as picked, round((avg(extract(epoch from s.picked_up_at - s.provider_confirmed_at))/3600)::numeric,1) as hours, count(*) filter (where s.picked_up_at is null and s.status='booked' and s.provider_confirmed_at < now() - interval '1 day') as late"),
                ['Code' => 'code', 'Warehouse' => 'name', 'Booked' => 'booked', 'Handed over' => 'picked', 'Hours from booking to pickup' => 'hours', 'Waiting more than a day' => 'late']],
            default => throw Problem::invalid('type', 'Unknown report.'),
        };
    }

    public static function preview(string $type, array $f, int $limit = 100): array
    {
        if ($type === 'courier_performance') {
            $days = max(1, (int) CarbonImmutable::parse($f['from'] ?? '-30 days')->diffInDays(now()));
            $rows = self::couriers($days);

            return ['columns' => ['Courier', 'Shipped', 'Delivered', 'RTO', 'NDR', 'Days to deliver', 'Delivery rate'], 'rows' => array_map(fn ($r) => [$r['courier'], $r['shipped'], $r['delivered'], $r['rto'], $r['ndr'], $r['days'], $r['delivery_rate'] === null ? '' : round($r['delivery_rate'] * 100, 1).'%'], $rows)];
        }
        [$q, $cols] = self::build($type, $f);

        return ['columns' => array_keys($cols), 'rows' => $q->limit($limit)->get()->map(fn ($r) => self::row($r, $cols, true))->all()];
    }

    private static function row(object $r, array $cols, bool $mask = false): array
    {
        return array_values(array_map(fn ($c, $h) => $c instanceof \Closure ? $c($r) : ($mask && $h === 'Phone' ? Phone::mask($r->$c) : $r->$c), $cols, array_keys($cols)));
    }

    public static function export(ReportExport $e): void
    {
        $e->update(['status' => 'running']);
        $tmp = tmpfile();
        fwrite($tmp, "\xEF\xBB\xBF");
        if ($e->type === 'courier_performance') {
            $p = self::preview($e->type, $e->filters);
            foreach ([$p['columns'], ...$p['rows']] as $r) {
                fwrite($tmp, Sheet::csvLine($r));
            }
        } else {
            [$q, $cols] = self::build($e->type, $e->filters);
            fwrite($tmp, Sheet::csvLine(array_keys($cols)));
            foreach ($q->cursor() as $r) {
                fwrite($tmp, Sheet::csvLine(self::row($r, $cols)));
            }
        }
        rewind($tmp);
        $key = Tenancy::require().'/reports/'.$e->id.'.csv';
        Storage::put($key, $tmp);
        $e->update(['status' => 'ready', 'file_key' => $key, 'expires_at' => now()->addDays(7)]);
    }
}
