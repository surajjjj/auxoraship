<?php

namespace App\Modules\Ndr;

use App\Models\Awb;
use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\NdrAction;
use App\Models\NdrCase;
use App\Models\Shipment;
use App\Models\TrackingEvent;
use App\Modules\Connectors\Custom\CustomHttp;
use App\Modules\Connectors\ProviderHttp;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Result;
use App\Modules\Events\Outbox;
use App\Modules\Notifications\Notifier;
use App\Modules\Shipments\ShipmentView;
use App\Support\Audit;
use App\Support\Phone;
use App\Support\Problem;
use App\Support\Sequence;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

final class NdrService
{
    public const ACTIONS = ['reattempt', 'reschedule', 'update_address', 'update_phone', 'return_to_origin'];

    /** What each courier documents. Everything else is shown as not available. */
    private const BY_COURIER = [
        'delhivery' => ['reattempt', 'reschedule', 'update_address', 'update_phone'], 'shadowfax' => ['reattempt', 'update_address', 'update_phone', 'return_to_origin'],
        'amazon_shipping' => ['reattempt', 'reschedule', 'update_address', 'return_to_origin'], 'ekart' => self::ACTIONS, 'shipway' => self::ACTIONS, 'shiprocket' => self::ACTIONS, 'test_courier' => self::ACTIONS,
    ];

    public static function reason(?string $text): string
    {
        $t = strtolower((string) $text);

        return match (true) {
            (bool) preg_match('/refus|reject|not interested|denied|did not order/', $t) => 'refused',
            (bool) preg_match('/cash|cod|payment|money|amount not/', $t) => 'cod_not_ready',
            (bool) preg_match('/reschedul|future|later date|asked to deliver|delay.*request|defer/', $t) => 'reschedule',
            (bool) preg_match('/address|incomplete|landmark|shifted|locality|pincode|wrong pin/', $t) => 'address_issue',
            (bool) preg_match('/phone|contact|call|not reachable|switched|unreachable|number/', $t) => 'phone_unreachable',
            (bool) preg_match('/out of delivery area|oda|not serviceable|restricted|entry/', $t) => 'out_of_area',
            (bool) preg_match('/unavailable|not available|closed|door|locked|absent|premises/', $t) => 'customer_unavailable',
            default => 'other',
        };
    }

    public static function fromTracking(Shipment $s, TrackingEvent $e): void
    {
        if ($s->direction === 'reverse') {
            return;
        }
        $text = $e->remarks ?: $e->provider_status;
        $attempts = TrackingEvent::where('shipment_id', $s->id)->where('canonical_status', 'ndr')->selectRaw("count(distinct date_trunc('hour', occurred_at)) as n")->value('n');
        $due = $e->occurred_at->addHours((int) Settings::get('ndr_respond_hours'));
        $c = NdrCase::where('shipment_id', $s->id)->whereNotIn('status', ['resolved', 'converted_to_rto'])->first();
        if ($c) {
            if ($attempts > $c->attempt_count) {
                $c->update(['attempt_count' => $attempts, 'status' => 'open', 'reason' => self::reason($text), 'provider_reason' => $text, 'respond_by' => $due]);
                Outbox::emit('ndr.opened', $s, self::event($c, $s));
            }

            return;
        }
        $c = NdrCase::create(['shipment_id' => $s->id, 'case_number' => Sequence::number('NDR'), 'reason' => self::reason($text), 'provider_reason' => $text, 'attempt_count' => max(1, $attempts), 'respond_by' => $due]);
        Outbox::emit('ndr.opened', $s, self::event($c, $s));
    }

    public static function event(NdrCase $c, Shipment $s): array
    {
        return ShipmentView::event($s) + $c->only('case_number', 'reason', 'provider_reason', 'attempt_count') + ['ndr_case_id' => $c->id];
    }

    public static function close(Shipment $s, string $status): void
    {
        foreach (NdrCase::where('shipment_id', $s->id)->whereNotIn('status', ['resolved', 'converted_to_rto'])->get() as $c) {
            $c->update(['status' => $status, 'resolved_at' => now()]);
            if ($status === 'resolved') {
                Outbox::emit('ndr.resolved', $s, self::event($c, $s));
            }
        }
    }

    public static function allowed(Shipment $s): array
    {
        $a = IntegrationAccount::find(CourierService::find($s->courier_service_id)?->integration_account_id);
        if (! $a || $a->status === 'revoked') {
            return ['contact_customer'];
        }
        $code = Registry::code($a);
        if ($code === 'custom') {
            $api = CustomHttp::for($a, new ProviderHttp($a, 60, true));

            return [...array_values(array_filter(self::ACTIONS, fn ($x) => $api->has("ndr_$x"))), 'contact_customer'];
        }

        return [...(self::BY_COURIER[$code] ?? []), 'contact_customer'];
    }

    /** @param array $d action, reschedule_on, address, phone, note */
    public static function act(NdrCase $c, array $d, string $by = 'seller'): NdrAction
    {
        $s = Shipment::findOrFail($c->shipment_id);
        if (in_array($c->status, ['resolved', 'converted_to_rto'], true)) {
            throw Problem::conflict('case_closed', 'This case is closed.');
        }
        $need = ['reschedule' => ['reschedule_on', 'Choose the new delivery date.'], 'update_address' => ['address', 'Write the new address.'], 'update_phone' => ['phone', 'Write the new phone number.']][$d['action']] ?? null;
        if ($need && empty($d[$need[0]])) {
            throw Problem::invalid($need[0], $need[1], 'required');
        }
        if (! empty($d['phone']) && ! ($d['phone'] = Phone::e164($d['phone']))) {
            throw Problem::invalid('phone', 'This phone number is not valid.');
        }
        $a = NdrAction::create(['ndr_case_id' => $c->id, 'action' => $d['action'], 'payload' => array_filter(array_intersect_key($d, array_flip(['reschedule_on', 'address', 'phone', 'note']))), 'requested_by' => $by]);
        Audit::log('ndr.action', $c, null, ['action' => $d['action'], 'requested_by' => $by]);

        // What a buyer asks for waits until the seller sends it.
        return $by === 'customer' ? $a : self::send($a);
    }

    public static function send(NdrAction $a): NdrAction
    {
        $claimed = NdrAction::where('id', $a->id)->where('status', 'queued')->update(['status' => 'sent']);
        if (! $claimed) {
            throw Problem::conflict('already_sent', 'This action was already sent.');
        }
        $a->refresh();
        $c = NdrCase::findOrFail($a->ndr_case_id);
        $s = Shipment::findOrFail($c->shipment_id);
        if ($a->action === 'contact_customer') {
            $n = Notifier::buyer($s, 'ndr', ['reason' => str_replace('_', ' ', $c->reason)]);
            $a->update(['status' => $n->status === 'suppressed' ? 'unsupported' : 'accepted', 'provider_response' => ['message' => $n->error ?? 'The email is on its way.']]);
            if ($a->status === 'accepted') {
                $c->update(['status' => 'awaiting_customer']);
            }

            return $a;
        }
        $awb = Awb::where('shipment_id', $s->id)->where('is_primary', true)->where('status', 'assigned')->firstOrFail();
        $account = IntegrationAccount::findOrFail($awb->integration_account_id);
        $p = $a->payload ?? [];
        $address = is_array($p['address'] ?? null) ? implode(', ', array_filter(array_intersect_key($p['address'], array_flip(['line1', 'line2', 'landmark', 'city', 'state', 'postal_code'])))) : ($p['address'] ?? null);
        $r = in_array($a->action, self::allowed($s), true)
            ? Registry::safely($account, fn () => Registry::courier($account)->ndr($awb->awb_number, $a->action, array_filter(['date' => $p['reschedule_on'] ?? null, 'address' => $address, 'phone' => $p['phone'] ?? null, 'note' => $p['note'] ?? null, 'ref' => $s->provider_shipment_id])))
            : Result::unavailable("{$account->label} does not document this action by API. Do it in the courier panel.");
        DB::transaction(function () use ($a, $c, $s, $r) {
            $pending = ! empty($r->data['pending']);
            $a->update(['status' => match ($r->status) {
                'ok' => $pending ? 'sent' : 'accepted', 'unavailable' => 'unsupported', 'unknown' => 'sent', default => 'rejected'
            }, 'provider_response' => array_filter(['message' => $r->message ?? ($pending ? 'The courier took the request and will work on it.' : 'The courier accepted it.'), 'reference' => $r->data['reference'] ?? null, 'request_id' => $r->requestId])]);
            if ($r->isOk() || $r->status === 'unknown') {
                $c->update(['status' => 'action_sent']);
            }
            if (in_array($a->status, ['accepted', 'rejected'], true)) {
                Outbox::emit("ndr.action_{$a->status}", $s, self::event($c, $s) + ['action' => $a->action, 'message' => $r->message]);
            }
        });

        return $a->refresh();
    }

    public static function present(NdrCase $c, bool $full = false): array
    {
        $s = $c->shipment;
        $out = $c->only('id', 'shipment_id', 'case_number', 'reason', 'provider_reason', 'attempt_count', 'status', 'respond_by', 'assigned_to', 'created_at', 'resolved_at') + ['allowed_actions' => in_array($c->status, ['resolved', 'converted_to_rto'], true) ? [] : self::allowed($s),
            'shipment_number' => $s->number, 'order_id' => $s->order_id, 'order_number' => $s->order->order_number, 'cod_amount_minor' => $s->cod_amount_minor, 'awb' => $s->awbs->firstWhere('is_primary', true)?->awb_number, 'courier' => $s->courierService?->courier?->name ?? $s->courierService?->name, 'is_test' => $s->is_test,
            'buyer' => $s->order->orderAddresses->firstWhere('type', 'shipping')?->only('name', 'phone_e164', 'city', 'postal_code')];

        return $full ? $out + ['actions' => $c->ndrActions()->orderByDesc('created_at')->get()->map(fn ($a) => $a->only('id', 'action', 'status', 'payload', 'requested_by', 'provider_response', 'created_at')), 'shipment' => ShipmentView::full($s)] : $out;
    }
}
