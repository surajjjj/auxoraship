<?php

namespace App\Modules\Tracking;

use App\Models\Awb;
use App\Models\Customer;
use App\Models\IntegrationAccount;
use App\Models\NdrCase;
use App\Models\ReturnRequest;
use App\Models\RtoRecord;
use App\Models\Shipment;
use App\Models\TrackingEvent;
use App\Modules\Connectors\Accounts;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Result;
use App\Modules\Events\Outbox;
use App\Modules\Finance\Freight;
use App\Modules\Ndr\NdrService;
use App\Modules\Orders\OrderService;
use App\Modules\Shipments\BookingService;
use App\Modules\Shipments\ShipmentService;
use App\Modules\Shipments\ShipmentView;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Tracker
{
    public const MOVING = ['booked', 'pickup_scheduled', 'picked_up', 'in_transit', 'out_for_delivery', 'ndr', 'rto_initiated', 'rto_in_transit'];

    private const RANK = ['info' => 0, 'pickup_scheduled' => 1, 'picked_up' => 2, 'in_transit' => 3, 'out_for_delivery' => 4, 'ndr' => 5, 'rto_initiated' => 6, 'rto_in_transit' => 7, 'delivered' => 9, 'rto_delivered' => 9, 'lost' => 9, 'damaged' => 9, 'cancelled' => 9];

    private const FINAL = ['delivered', 'rto_delivered', 'lost', 'damaged', 'cancelled'];

    /** A link that anyone with it can open. It holds a signature, so numbers cannot be guessed. */
    public static function publicUrl(Shipment $s): string
    {
        return rtrim(config('auxoraship.panel_url'), '/').'/track/'.self::token($s->id);
    }

    public static function token(string $shipmentId): string
    {
        $raw = hex2bin(str_replace('-', '', Tenancy::require().$shipmentId));

        return rtrim(strtr(base64_encode($raw.substr(hash_hmac('sha256', 'track'.$raw, config('auxoraship.hash_key'), true), 0, 10)), '+/', '-_'), '=');
    }

    /** @return array{string, string}|null tenant and shipment */
    public static function open(string $token): ?array
    {
        $b = base64_decode(strtr($token, '-_', '+/'), true);
        if ($b === false || strlen($b) !== 42 || ! hash_equals(substr(hash_hmac('sha256', 'track'.substr($b, 0, 32), config('auxoraship.hash_key'), true), 0, 10), substr($b, 32))) {
            return null;
        }
        $id = fn (string $x) => preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', bin2hex($x));

        return [$id(substr($b, 0, 16)), $id(substr($b, 16, 16))];
    }

    public static function refresh(Awb $awb): Result
    {
        $a = IntegrationAccount::findOrFail($awb->integration_account_id);
        $r = Registry::safely($a, fn () => Registry::courier($a)->track($awb->awb_number));
        if ($r->isOk()) {
            self::record($awb, $r->data['events'], 'poll', null, $r->data['promised_on'] ?? null);
        } elseif ($r->status === 'unknown' || in_array($r->code, ['not_sent', 'provider_rate_limit'], true)) {
            throw new \RuntimeException('Tracking could not be read: '.$r->message);
        }

        return $r;
    }

    /** Saves new scans. Repeated scans are dropped, and late ones do not turn the status back. */
    public static function record(Awb $awb, array $events, string $source, ?string $inboundId = null, ?string $promised = null): int
    {
        if (! $awb->shipment_id) {
            return 0;
        }

        return DB::transaction(function () use ($awb, $events, $source, $inboundId, $promised) {
            $s = Shipment::where('id', $awb->shipment_id)->lockForUpdate()->firstOrFail();
            $new = 0;
            foreach ($events as $e) {
                if (empty($e['at'])) {
                    continue;
                }
                $at = CarbonImmutable::parse($e['at'])->utc();
                if ($at->gt(now()->addDay())) {
                    continue;
                }
                $new += DB::table('tracking_events')->insertOrIgnore(['tenant_id' => Tenancy::require(), 'shipment_id' => $s->id, 'awb_id' => $awb->id, 'source' => $source, 'dedupe_hash' => '\\x'.hash('sha256', implode('|', [$awb->awb_number, $e['status'], $at->getTimestamp(), mb_strtolower((string) $e['location'])])),
                    'provider_status' => mb_substr($e['text'] ?: $e['status'], 0, 200), 'canonical_status' => $e['canonical'], 'location' => $e['location'], 'remarks' => $e['remarks'], 'occurred_at' => $at, 'inbound_event_id' => $inboundId]);
            }
            $s->last_tracked_at = now();
            if ($promised && $s->promised_delivery_on?->toDateString() !== $promised) {
                $s->promised_delivery_on = $promised;
            }
            $s->save();
            if ($new && $awb->is_primary) {
                self::advance($s);
            }

            return $new;
        });
    }

    /** Sets the status from the newest scan that says something. */
    private static function advance(Shipment $s): void
    {
        $e = TrackingEvent::where('shipment_id', $s->id)->where('canonical_status', '!=', 'info')->orderByDesc('occurred_at')->get()
            ->sort(fn ($a, $b) => [$b->occurred_at->getTimestamp(), self::RANK[$b->canonical_status]] <=> [$a->occurred_at->getTimestamp(), self::RANK[$a->canonical_status]])->first();
        if (! $e || $e->canonical_status === $s->status) {
            // A second failed attempt keeps the status but still counts.
            if ($e && $e->canonical_status === 'ndr') {
                NdrService::fromTracking($s, $e);
            }

            return;
        }
        $to = $e->canonical_status;
        $from = $s->status;
        if (in_array($from, self::FINAL, true) || in_array($from, ['draft', 'booking', 'booking_failed', 'booking_unknown'], true)) {
            return;
        }
        if ($to === 'cancelled') {
            BookingService::markCancelled($s);

            return;
        }
        $s->status = $to;
        if (self::RANK[$to] >= 2 && ! $s->picked_up_at) {
            $s->picked_up_at = TrackingEvent::where('shipment_id', $s->id)->whereNotIn('canonical_status', ['info', 'pickup_scheduled'])->min('occurred_at');
        }
        if ($to === 'delivered') {
            $s->delivered_at = $e->occurred_at;
        }
        $s->save();
        if (self::RANK[$to] >= 2) {
            ShipmentService::dispatched($s);
            ShipmentService::resolveExceptions($s, ['pickup_delayed', 'stuck_in_transit']);
        }
        $data = ShipmentView::event($s) + ['location' => $e->location, 'occurred_at' => $e->occurred_at->utc()->format('Y-m-d\TH:i:s\Z')];
        if (in_array($to, ['picked_up', 'in_transit', 'out_for_delivery', 'delivered'], true)) {
            Outbox::emit("tracking.$to", $s, $data);
        }
        match ($to) {
            'ndr' => NdrService::fromTracking($s, $e),
            'delivered' => self::delivered($s),
            'rto_initiated', 'rto_in_transit' => self::rto($s, $e),
            'rto_delivered' => self::rtoDelivered($s, $e),
            'lost', 'damaged' => ShipmentService::exception($s, $to, "The courier reports this parcel as $to."),
            default => null,
        };
        if ($s->direction === 'reverse' && in_array($to, ['picked_up', 'in_transit', 'out_for_delivery'], true)) {
            ReturnRequest::where('reverse_shipment_id', $s->id)->where('status', 'pickup_booked')->update(['status' => 'in_transit']);
        }
        OrderService::settle($s->order);
    }

    private static function delivered(Shipment $s): void
    {
        NdrService::close($s, 'resolved');
        if ($s->direction === 'reverse') {
            // Back at the warehouse. The goods still have to be checked before a refund.
            foreach (ReturnRequest::where('reverse_shipment_id', $s->id)->whereIn('status', ['pickup_booked', 'in_transit'])->get() as $r) {
                $r->update(['status' => 'received']);
                Outbox::emit('return.received', $r, ['return_id' => $r->id, 'number' => $r->number, 'order_id' => $r->order_id]);
            }

            return;
        }
        Freight::codExpected($s);
    }

    private static function rto(Shipment $s, TrackingEvent $e): void
    {
        $r = RtoRecord::firstOrCreate(['shipment_id' => $s->id], ['ndr_case_id' => NdrCase::where('shipment_id', $s->id)->orderByDesc('created_at')->value('id'), 'reason' => $e->remarks ?? $e->provider_status, 'initiated_at' => $e->occurred_at]);
        NdrService::close($s, 'converted_to_rto');
        if ($r->wasRecentlyCreated) {
            if ($c = $s->order->customer_id) {
                Customer::where('id', $c)->increment('rto_count');
            }
            Freight::rtoEstimate($s);
            Outbox::emit('rto.initiated', $s, ShipmentView::event($s) + ['rto_id' => $r->id, 'reason' => $r->reason]);
        }
    }

    private static function rtoDelivered(Shipment $s, TrackingEvent $e): void
    {
        self::rto($s, $e);
        $r = RtoRecord::where('shipment_id', $s->id)->firstOrFail();
        $r->update(['delivered_at' => $e->occurred_at]);
        Outbox::emit('rto.delivered', $s, ShipmentView::event($s) + ['rto_id' => $r->id]);
    }

    /** Fetches news for parcels that were not checked for 30 minutes. Webhooks can be lost, so this always runs. */
    public static function poll(int $limit = 500): int
    {
        $n = 0;
        $due = Awb::where('awbs.status', 'assigned')->where('is_primary', true)->whereIn('shipment_id', Shipment::whereIn('status', self::MOVING)->where(fn ($q) => $q->whereNull('last_tracked_at')->orWhere('last_tracked_at', '<', now()->subMinutes(30)))->orderByRaw('last_tracked_at nulls first')->limit($limit)->select('id'))->get();
        foreach ($due->groupBy('integration_account_id') as $id => $rows) {
            $a = IntegrationAccount::findOrFail($id);
            if (! in_array($a->status, ['active', 'error'], true) || Registry::code($a) === 'test_courier') {
                continue;
            }
            foreach ($rows->chunk(50) as $part) {
                try {
                    $answers = Registry::courier($a)->trackMany($part->pluck('awb_number')->all());
                } catch (LoginFailed $e) {
                    Accounts::markError($a, $e->getMessage());
                    break;
                }
                foreach ($part as $awb) {
                    $r = $answers[$awb->awb_number] ?? null;
                    if ($r?->isOk()) {
                        $n += self::record($awb, $r->data['events'], 'poll', null, $r->data['promised_on'] ?? null);
                    } else {
                        Shipment::where('id', $awb->shipment_id)->update(['last_tracked_at' => now()]); // Move on; it is asked again in 30 minutes.
                    }
                }
            }
        }

        return $n;
    }
}
