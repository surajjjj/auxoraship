<?php

namespace App\Modules\Platform;

use App\Models\AutomationRun;
use App\Models\BookingAttempt;
use App\Models\Customer;
use App\Models\DataRequest;
use App\Models\InboundEvent;
use App\Models\IntegrationAccount;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OutboxEvent;
use App\Models\Pickup;
use App\Models\ReconciliationRun;
use App\Models\Shipment;
use App\Models\ShipmentException;
use App\Models\SyncCursor;
use App\Models\WebhookDelivery;
use App\Modules\Automation\RunAutomation;
use App\Modules\Connectors\Result;
use App\Modules\Events\DeliverWebhook;
use App\Modules\Events\Outbox;
use App\Modules\Events\ProcessInbound;
use App\Modules\Events\PublishEvents;
use App\Modules\Files\PullFiles;
use App\Modules\Finance\RunReconciliation;
use App\Modules\Orders\CodConfirm;
use App\Modules\Orders\PullOrders;
use App\Modules\Prepaid\Recharges;
use App\Modules\Shipments\BookingService;
use App\Modules\Shipments\BookShipment;
use App\Modules\Shipments\ShipmentService;
use App\Modules\Shipments\ShipmentView;
use App\Modules\Tracking\Tracker;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/** The regular work of one company. The scheduler calls these. */
final class Housekeeping
{
    /** Every minute: starts again whatever a crash or a restart left behind. */
    public static function tick(): void
    {
        if (OutboxEvent::whereNull('published_at')->exists()) {
            PublishEvents::dispatch();
        }
        foreach (WebhookDelivery::whereIn('status', ['pending', 'retrying', 'delivering'])->where('next_attempt_at', '<=', now())->limit(500)->pluck('id') as $id) {
            DeliverWebhook::dispatch($id);
        }
        foreach (InboundEvent::whereIn('status', ['received', 'processing', 'failed'])->where(fn ($q) => $q->where('next_attempt_at', '<=', now())->orWhere(fn ($x) => $x->whereNull('next_attempt_at')->where('created_at', '<', now()->subMinutes(2))))->limit(500)->pluck('id') as $id) {
            ProcessInbound::dispatch($id);
        }
        foreach (AutomationRun::where(fn ($q) => $q->where('status', 'waiting')->where('resume_at', '<=', now()))->orWhere(fn ($q) => $q->where('status', 'running')->where('updated_at', '<', now()->subMinutes(15)))->limit(500)->pluck('id') as $id) {
            RunAutomation::dispatch($id);
        }
        foreach (SyncCursor::where('next_poll_at', '<=', now())->pluck('integration_account_id') as $id) {
            $kind = IntegrationAccount::whereIn('status', ['active', 'error'])->where('id', $id)->value('kind');
            if ($kind) {
                $kind === 'service' ? PullFiles::dispatch($id) : PullOrders::dispatch($id);
            }
        }
        Recharges::watch();
        // The worker died in the middle of a booking. Nobody knows what the courier did, so it is never sent again.
        foreach (BookingAttempt::where('status', 'sent')->where('created_at', '<', now()->subMinutes(5))->get() as $a) {
            if ($a->provider_reference === 'sending') {
                BookingService::finish($a, Result::unknown('The booking was interrupted before the answer was saved.'));
            } else {
                BookShipment::dispatch($a->id);
            }
        }
    }

    /** Every hour: finds parcels and pickups that need a look. */
    public static function watch(): void
    {
        CodConfirm::watch();
        foreach (Shipment::whereIn('status', ['booked', 'pickup_scheduled'])->where('is_test', false)->where('provider_confirmed_at', '<', now()->subDays(2))->lazyById(200) as $s) {
            if (! ShipmentException::where('shipment_id', $s->id)->where('type', 'pickup_delayed')->exists()) {
                ShipmentService::exception($s, 'pickup_delayed', 'Booked more than two days ago and not picked up yet.');
            }
        }
        foreach (Shipment::whereIn('status', ['picked_up', 'in_transit'])->where('is_test', false)->where('picked_up_at', '<', now()->subDays(3))->lazyById(200) as $s) {
            if ($s->trackingEvents()->max('occurred_at') < now()->subDays(3)->utc()->toDateTimeString() && ! ShipmentException::where('shipment_id', $s->id)->where('type', 'stuck_in_transit')->where('status', '!=', 'resolved')->exists()) {
                ShipmentService::exception($s, 'stuck_in_transit', 'No new scan for three days.');
            }
        }
        $today = now('Asia/Kolkata')->toDateString();
        foreach (Shipment::whereIn('status', Tracker::MOVING)->where('direction', 'forward')->where('is_test', false)->where('promised_delivery_on', '<', $today)->whereNotIn('id', OutboxEvent::where('event_type', 'tracking.delayed')->select('aggregate_id'))->lazyById(200) as $s) {
            Outbox::emit('tracking.delayed', $s, ShipmentView::event($s) + ['promised_delivery_on' => $s->promised_delivery_on->toDateString()]);
        }
        foreach (Pickup::whereIn('status', ['requested', 'confirmed'])->where('pickup_date', '<', $today)->get() as $p) {
            $left = Shipment::whereIn('id', $p->pickupShipments()->select('shipment_id'))->whereIn('status', ['booked', 'pickup_scheduled'])->count();
            $p->update(['status' => $left ? 'missed' : 'completed']);
            if ($left) {
                Outbox::emit('pickup.missed', $p, ['pickup_id' => $p->id, 'pickup_date' => $p->pickup_date->toDateString(), 'left' => $left, 'shipment_id' => $p->pickupShipments()->value('shipment_id')]);
            }
        }
    }

    /** Every night: courier records for the score, and the routine money checks. */
    public static function nightly(): void
    {
        DB::statement("insert into courier_performance_daily (tenant_id, courier_service_id, stat_date, destination_zone, shipped, delivered, rto, ndr, delayed, total_transit_hours)
            select s.tenant_id, s.courier_service_id, (s.picked_up_at at time zone 'Asia/Kolkata')::date, coalesce((select q.score_detail->>'zone' from rate_quotes q where q.id = s.rate_quote_id), 'D'),
              count(*), count(*) filter (where s.status='delivered'), count(*) filter (where s.status like 'rto%'), count(*) filter (where exists (select 1 from ndr_cases n where n.shipment_id = s.id)),
              count(*) filter (where s.promised_delivery_on is not null and coalesce((s.delivered_at at time zone 'Asia/Kolkata')::date, current_date) > s.promised_delivery_on), coalesce(sum(extract(epoch from s.delivered_at - s.picked_up_at)/3600) filter (where s.status='delivered'), 0)::bigint
            from shipments s where s.tenant_id = ? and not s.is_test and s.direction='forward' and s.picked_up_at > now() - interval '100 days' group by 1,2,3,4
            on conflict (tenant_id, courier_service_id, stat_date, destination_zone) do update set shipped=excluded.shipped, delivered=excluded.delivered, rto=excluded.rto, ndr=excluded.ndr, delayed=excluded.delayed, total_transit_hours=excluded.total_transit_hours", [Tenancy::require()]);
        $day = now('Asia/Kolkata');
        foreach (['cod' => 45, 'tracking' => 30, 'orders' => 2] as $type => $days) {
            if ($type === 'orders' && ! IntegrationAccount::where('kind', 'channel')->where('status', 'active')->exists()) {
                continue;
            }
            $r = ReconciliationRun::create(['type' => $type, 'period_start' => $day->copy()->subDays($days)->toDateString(), 'period_end' => $day->toDateString(), 'status' => 'running']);
            RunReconciliation::dispatch($r->id);
        }
    }

    /** Removes what identifies a buyer. Amounts, tax invoices and the ledger stay, because the law asks for them. */
    public static function erase(DataRequest $d): void
    {
        $c = Customer::findOrFail($d->customer_id);
        if (Shipment::whereIn('order_id', Order::where('customer_id', $c->id)->select('id'))->whereIn('status', Tracker::MOVING)->exists()) {
            throw Problem::conflict('parcel_moving', 'A parcel for this buyer is still moving. Finish it first.');
        }
        DB::transaction(function () use ($c, $d) {
            OrderAddress::whereIn('order_id', Order::where('customer_id', $c->id)->select('id'))->update(['name' => 'Erased', 'phone_e164' => null, 'line1' => 'Erased', 'line2' => null, 'landmark' => null, 'latitude' => null, 'longitude' => null]);
            Notification::where('customer_id', $c->id)->update(['recipient' => null, 'body' => null, 'title' => null]);
            $c->update(['name' => null, 'phone_e164' => null, 'email' => null, 'phone_hash' => null, 'anonymised_at' => now()]);
            $d->update(['status' => 'completed', 'completed_at' => now()]);
        });
    }
}
