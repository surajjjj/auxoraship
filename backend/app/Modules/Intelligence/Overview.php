<?php

namespace App\Modules\Intelligence;

use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

final class Overview
{
    public static function get(int $days = 30): array
    {
        $t = Tenancy::require();
        $tz = Settings::timezone();
        $from = now($tz)->subDays($days - 1)->startOfDay()->utc();
        $one = fn (string $sql, array $b = []) => DB::selectOne($sql, $b);
        $o = $one("select count(*) filter (where status='new') as fix, count(*) filter (where status='ready') as ready, count(*) filter (where status='on_hold') as hold, count(*) filter (where placed_at >= ?) as placed, coalesce(sum(total_minor) filter (where placed_at >= ? and status<>'cancelled'),0) as sales from orders where tenant_id=?", [$from, $from, $t]);
        $s = $one("select count(*) filter (where status in ('booked','pickup_scheduled')) as to_pick, count(*) filter (where status in ('picked_up','in_transit','out_for_delivery')) as moving, count(*) filter (where status='booking_unknown') as unknown, count(*) filter (where status='booking_failed') as failed,
            count(*) filter (where delivered_at >= ?) as delivered, count(*) filter (where status like 'rto%' and provider_confirmed_at >= ?) as rto, count(*) filter (where provider_confirmed_at >= ? and status<>'cancelled') as shipped from shipments where tenant_id=? and not is_test and direction='forward'", [$from, $from, $from, $t]);
        $n = $one("select count(*) as open, count(*) filter (where respond_by < now()) as late from ndr_cases where tenant_id=? and status in ('open','awaiting_customer')", [$t]);
        $cod = $one("select coalesce(sum(cod_amount_minor),0) as due, count(*) as n from shipments s where tenant_id=? and not is_test and status='delivered' and cod_amount_minor>0 and not exists (select 1 from cod_remittance_lines l where l.shipment_id=s.id)", [$t]);
        $x = $one("select count(*) as n from shipment_exceptions where tenant_id=? and status<>'resolved'", [$t]);
        $cost = $one("select coalesce(sum(c.amount_minor),0) as v from shipment_charges c join shipments s on s.id=c.shipment_id where c.tenant_id=? and c.stage='booked' and s.provider_confirmed_at >= ?", [$t, $from]);
        // Each table is read once and grouped by the company's own day. $from keeps old rows out.
        $series = DB::select("with days as (select generate_series((now() at time zone ?)::date - (?::int - 1), (now() at time zone ?)::date, '1 day')::date as d),
            o as (select (placed_at at time zone ?)::date as d, count(*) as n from orders where tenant_id=? and placed_at >= ? group by 1),
            s as (select (provider_confirmed_at at time zone ?)::date as d, count(*) as n from shipments where tenant_id=? and not is_test and direction='forward' and status<>'cancelled' and provider_confirmed_at >= ? group by 1),
            e as (select (delivered_at at time zone ?)::date as d, count(*) as n from shipments where tenant_id=? and not is_test and direction='forward' and delivered_at >= ? group by 1)
            select to_char(d,'YYYY-MM-DD') as day, coalesce(o.n,0) as orders, coalesce(s.n,0) as shipped, coalesce(e.n,0) as delivered from days left join o using (d) left join s using (d) left join e using (d) order by 1", [$tz, $days, $tz, $tz, $t, $from, $tz, $t, $from, $tz, $t, $from]);
        $setup = $one("select (select count(*) from warehouses where tenant_id=? and is_active) as warehouses, (select count(*) from integration_accounts where tenant_id=? and kind='courier' and status='active' and environment='live') as couriers,
            (select count(*) from integration_accounts where tenant_id=? and kind='courier' and status='active' and environment='sandbox') as test_couriers, (select count(*) from integration_accounts where tenant_id=? and kind='channel' and status='active') as stores,
            (select count(*) from integration_accounts where tenant_id=? and status='error') as broken, (select count(*) from orders where tenant_id=?) as orders", [$t, $t, $t, $t, $t, $t]);

        return ['days' => $days, 'orders' => (array) $o, 'shipments' => (array) $s, 'ndr' => (array) $n, 'cod' => (array) $cod, 'exceptions' => (int) $x->n, 'freight_minor' => (int) $cost->v, 'series' => $series, 'setup' => (array) $setup, 'couriers' => Reports::couriers($days)];
    }
}
