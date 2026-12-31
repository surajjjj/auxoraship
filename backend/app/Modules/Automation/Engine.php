<?php

namespace App\Modules\Automation;

use App\Models\AutomationRule;
use App\Models\AutomationRuleVersion;
use App\Models\AutomationRun;
use App\Models\AutomationRunStep;
use App\Models\CourierService;
use App\Models\Customer;
use App\Models\NdrCase;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\Shipment;
use App\Modules\Events\Outbox;
use App\Modules\Ndr\NdrService;
use App\Modules\Notifications\Notifier;
use App\Modules\Notifications\Templates;
use App\Modules\Orders\OrderIngestor;
use App\Modules\Orders\OrderService;
use App\Modules\Shipments\BookingService;
use App\Modules\Shipments\ShipmentService;
use App\Support\Actor;
use App\Support\Conditions;
use App\Support\Problem;
use Illuminate\Support\Str;

/** When something happens, check the conditions, then run the actions one after another. Every step is written down. */
final class Engine
{
    public const TRIGGERS = [
        'order.created' => 'A new order arrives', 'order.updated' => 'An order changes', 'order.cod_confirmed' => 'The buyer confirms a COD order', 'shipment.booked' => 'A courier is booked', 'shipment.booking_failed' => 'A booking fails', 'shipment.exception_opened' => 'A shipment has a problem',
        'pickup.missed' => 'A pickup is missed', 'tracking.out_for_delivery' => 'A parcel is out for delivery', 'tracking.delivered' => 'A parcel is delivered', 'tracking.delayed' => 'A parcel is late', 'ndr.opened' => 'A delivery fails (NDR)', 'rto.initiated' => 'A parcel starts coming back (RTO)', 'return.requested' => 'A return is requested',
    ];

    /** type => [label, fields] */
    public const ACTIONS = [
        'delay' => ['Wait', ['minutes']], 'hold_order' => ['Put the order on hold', ['reason']], 'cancel_order' => ['Cancel the order', ['reason']], 'add_tag' => ['Add a tag', ['tag']],
        'book_shipment' => ['Book the courier chosen by the rules', []], 'ndr_action' => ['Ask the courier for an NDR action', ['action']], 'block_customer' => ['Block the buyer', []],
        'open_exception' => ['Mark the shipment for a check', ['detail']], 'notify_team' => ['Tell the team', ['message']], 'notify_buyer' => ['Email the buyer', ['template']], 'sms_buyer' => ['Send the buyer an SMS', ['template']], 'whatsapp_buyer' => ['Send the buyer a WhatsApp message', ['template']],
    ];

    private const RETRY = [5, 30, 120];

    public static function validate(array $d): void
    {
        Conditions::validate($d['conditions'] ?? []);
        if (empty($d['actions']) || ! array_is_list($d['actions']) || count($d['actions']) > 20) {
            throw Problem::invalid('definition.actions', 'Add between 1 and 20 actions.');
        }
        foreach ($d['actions'] as $k => $a) {
            $def = self::ACTIONS[$a['type'] ?? ''] ?? throw Problem::invalid("definition.actions.$k", 'Unknown action.');
            foreach ($def[1] as $f) {
                if (! isset($a[$f]) || trim((string) $a[$f]) === '') {
                    throw Problem::invalid("definition.actions.$k.$f", "{$def[0]}: fill in $f.");
                }
            }
            if ($a['type'] === 'delay' && (! is_numeric($a['minutes']) || $a['minutes'] < 1 || $a['minutes'] > 43200)) {
                throw Problem::invalid("definition.actions.$k.minutes", 'Wait between 1 minute and 30 days.');
            }
            if ($a['type'] === 'book_shipment' && ! empty($a['courier_service_id']) && ! (Str::isUuid($a['courier_service_id']) && CourierService::whereKey($a['courier_service_id'])->exists())) {
                throw Problem::invalid("definition.actions.$k.courier_service_id", 'Choose a courier service from the list.');
            }
            if ($a['type'] === 'ndr_action' && ! in_array($a['action'], ['reattempt', 'return_to_origin', 'contact_customer'], true)) {
                throw Problem::invalid("definition.actions.$k.action", 'Choose a new attempt, a return or an email to the buyer.');
            }
            if (in_array($a['type'], ['notify_buyer', 'sms_buyer', 'whatsapp_buyer'], true) && (! isset(Templates::ALL[$a['template']]) || in_array($a['template'], Templates::ORDER_ONLY, true))) {
                throw Problem::invalid("definition.actions.$k.template", 'Unknown template.');
            }
        }
    }

    /** @return list<string> ids of the runs to start */
    public static function match(OutboxEvent $e): array
    {
        $out = [];
        foreach (AutomationRule::where('trigger_event', $e->event_type)->where('status', 'active')->orderBy('priority')->orderBy('created_at')->get() as $rule) {
            $v = AutomationRuleVersion::where('automation_rule_id', $rule->id)->where('version', $rule->current_version)->firstOrFail();
            // A rule that keeps triggering itself on the same record is stopped.
            $recent = AutomationRun::whereIn('automation_rule_version_id', AutomationRuleVersion::where('automation_rule_id', $rule->id)->select('id'))->where('created_at', '>', now()->subHour())
                ->whereIn('trigger_event_id', OutboxEvent::where('aggregate_id', $e->aggregate_id)->where('event_type', $e->event_type)->select('id'))->count();
            if ($recent >= 5) {
                continue;
            }
            $out[] = AutomationRun::create(['automation_rule_version_id' => $v->id, 'trigger_event_id' => $e->id, 'status' => 'running'])->id;
        }

        return $out;
    }

    public static function run(AutomationRun $run): void
    {
        if (in_array($run->status, ['succeeded', 'skipped', 'failed'], true)) {
            return;
        }
        $v = AutomationRuleVersion::findOrFail($run->automation_rule_version_id);
        $e = OutboxEvent::findOrFail($run->trigger_event_id);
        $actor = Actor::current();
        Actor::become(new Actor('automation', $v->automation_rule_id));
        $run->update(['status' => 'running', 'resume_at' => null]);
        try {
            [$order, $shipment] = self::subject($e);
            $facts = $shipment ? Facts::shipment($shipment) : ($order ? Facts::order($order) : []);
            $ok = Conditions::match($v->definition['conditions'] ?? [], $facts);
            self::step($run, 'conditions', 'condition', $ok ? 'succeeded' : 'skipped', $v->definition['conditions'] ?? [], array_intersect_key($facts, array_flip(['order', 'destination', 'customer', 'risk', 'shipment', 'ndr'])));
            if (! $ok) {
                $run->update(['status' => 'skipped', 'finished_at' => now()]);

                return;
            }
            foreach ($v->definition['actions'] as $k => $a) {
                $key = 'action-'.($k + 1);
                $old = AutomationRunStep::where('automation_run_id', $run->id)->where('step_key', $key)->first();
                if ($old && in_array($old->status, ['succeeded', 'skipped'], true)) {
                    continue;
                }
                if ($a['type'] === 'delay') {
                    self::step($run, $key, 'delay', 'succeeded', $a);
                    $run->update(['status' => 'waiting', 'resume_at' => now()->addMinutes((int) $a['minutes'])]);

                    return;
                }
                try {
                    $done = self::act($a, $order?->refresh(), $shipment?->refresh());
                    self::step($run, $key, 'action', 'succeeded', $a, ['message' => $done]);
                } catch (Problem $x) {
                    // The answer would be the same next time, so there is no retry.
                    self::step($run, $key, 'action', 'failed', $a, null, $x->getMessage());
                    self::fail($run, $x->getMessage());

                    return;
                } catch (\Throwable $x) {
                    $n = ($old?->attempts ?? 0) + 1;
                    $wait = self::RETRY[$n - 1] ?? null;
                    self::step($run, $key, 'action', $wait ? 'retrying' : 'failed', $a, null, $x->getMessage(), $n);
                    report($x);
                    $wait ? $run->update(['status' => 'waiting', 'resume_at' => now()->addMinutes($wait)]) : self::fail($run, $x->getMessage());

                    return;
                }
            }
            $run->update(['status' => 'succeeded', 'finished_at' => now()]);
        } finally {
            Actor::become($actor);
        }
    }

    private static function fail(AutomationRun $run, string $why): void
    {
        $run->update(['status' => 'failed', 'error' => mb_substr($why, 0, 500), 'finished_at' => now()]);
        $rule = AutomationRule::find(AutomationRuleVersion::find($run->automation_rule_version_id)->automation_rule_id);
        Outbox::emit('automation.run_failed', $run, ['automation_run_id' => $run->id, 'rule_id' => $rule->id, 'rule' => $rule->name, 'error' => $why]);
    }

    private static function step(AutomationRun $run, string $key, string $type, string $status, ?array $in = null, ?array $out = null, ?string $error = null, int $attempts = 1): void
    {
        AutomationRunStep::updateOrCreate(['automation_run_id' => $run->id, 'step_key' => $key], ['type' => $type, 'status' => $status, 'attempts' => $attempts, 'input' => $in, 'output' => $out, 'error' => $error ? mb_substr($error, 0, 500) : null]);
    }

    /** @return array{?Order, ?Shipment} */
    public static function subject(OutboxEvent $e): array
    {
        $s = isset($e->payload['shipment_id']) ? Shipment::find($e->payload['shipment_id']) : null;
        $o = $s ? $s->order : (isset($e->payload['order_id']) ? Order::find($e->payload['order_id']) : null);

        return [$o, $s];
    }

    private static function act(array $a, ?Order $o, ?Shipment $s): string
    {
        $order = fn () => $o ?? throw Problem::conflict('no_order', 'There is no order for this action.');
        $ship = fn () => $s ?? throw Problem::conflict('no_shipment', 'There is no shipment for this action.');
        switch ($a['type']) {
            case 'hold_order':
                OrderService::hold($order(), $a['reason'], 'automation');

                return 'The order is on hold.';
            case 'cancel_order':
                OrderService::cancel($order(), $a['reason'], 'automation');

                return 'The order is cancelled.';
            case 'add_tag':
                $order()->update(['tags' => array_values(array_unique([...($o->tags ?? []), $a['tag']]))]);
                OrderIngestor::event($o, 'tagged', null, null, 'automation', ['tag' => $a['tag']]);

                return "Tag {$a['tag']} added.";
            case 'book_shipment':
                $x = $s && in_array($s->status, ['draft', 'booking_failed'], true) ? $s : ShipmentService::create($order(), []);

                $service = $a['courier_service_id'] ?? null;

                return 'Booking started for '.BookingService::start($x, null, $service, $service ? 'Chosen by automation' : null)->number.'.';
            case 'ndr_action':
                $c = NdrCase::where('shipment_id', $ship()->id)->whereNotIn('status', ['resolved', 'converted_to_rto'])->first() ?? throw Problem::conflict('no_ndr', 'There is no open NDR case.');
                $r = NdrService::act($c, ['action' => $a['action'], 'note' => $a['note'] ?? null], 'automation');
                if (in_array($r->status, ['rejected', 'unsupported'], true)) {
                    throw Problem::conflict('ndr_'.$r->status, $r->provider_response['message'] ?? 'The courier did not accept it.');
                }

                return 'Asked the courier: '.str_replace('_', ' ', $a['action']).'.';
            case 'block_customer':
                Customer::where('id', $order()->customer_id)->update(['is_blocked' => true]);

                return 'The buyer is blocked.';
            case 'open_exception':
                ShipmentService::exception($ship(), 'other', $a['detail']);

                return 'Marked for a check.';
            case 'notify_team':
                Notifier::team(['owner', 'admin', 'operations'], Templates::fill($a['message'], ['order_number' => $o?->order_number, 'shipment_number' => $s?->number]), $s ? "/shipments?id={$s->id}" : ($o ? "/orders?id={$o->id}" : '/'));

                return 'The team was told.';
            case 'notify_buyer':
            case 'sms_buyer':
            case 'whatsapp_buyer':
                $n = Notifier::buyer($ship(), $a['template'], [], ['notify_buyer' => 'email', 'sms_buyer' => 'sms', 'whatsapp_buyer' => 'whatsapp'][$a['type']]);
                if ($n->status === 'suppressed') {
                    throw Problem::conflict('not_sent', $n->error);
                }

                return 'The message is on its way.';
        }
        throw new \LogicException('Unknown action');
    }
}
