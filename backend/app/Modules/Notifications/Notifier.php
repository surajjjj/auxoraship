<?php

namespace App\Modules\Notifications;

use App\Models\Customer;
use App\Models\IntegrationAccount;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Modules\Connectors\Registry;
use App\Modules\Tracking\Tracker;
use App\Support\Settings;
use App\Support\Tenancy;

final class Notifier
{
    /** Events that people in the company hear about: event => [title, screen, roles]. */
    private const TEAM = [
        'shipment.booking_failed' => ['Booking failed for {{number}}', '/shipments?id={{shipment_id}}', ['owner', 'admin', 'operations']],
        'shipment.booking_unknown' => ['The courier did not confirm {{number}}. Check before you book again.', '/shipments?id={{shipment_id}}', ['owner', 'admin', 'operations']],
        'integration.error' => ['{{label}} stopped working', '/integrations?id={{integration_id}}', ['owner', 'admin']],
        'pickup.failed' => ['A pickup request was refused', '/pickups', ['owner', 'admin', 'operations', 'warehouse']],
        'inventory.low_stock' => ['{{sku}} is running low: {{available}} left', '/inventory', ['owner', 'admin', 'warehouse']],
        'weight_discrepancy.opened' => ['Courier charged more weight for {{awb}}', '/finance?tab=weight', ['owner', 'admin', 'finance']],
        'reconciliation.mismatch_found' => ['Reconciliation found {{count}} differences', '/reconciliation', ['owner', 'admin', 'finance']],
        'automation.run_failed' => ['Automation "{{rule}}" failed', '/automation', ['owner', 'admin']],
        'wallet.low_balance' => ['{{label}} wallet is low', '/finance', ['owner', 'admin', 'finance']],
    ];

    private const BUYER = ['tracking.out_for_delivery' => 'out_for_delivery', 'tracking.delivered' => 'delivered', 'ndr.opened' => 'ndr'];

    public static function onEvent(OutboxEvent $e): void
    {
        if (isset(self::TEAM[$e->event_type])) {
            [$title, $link, $roles] = self::TEAM[$e->event_type];
            self::team($roles, Templates::fill($title, $e->payload), Templates::fill($link, $e->payload), $e->payload['error'] ?? null);
        }
        $code = self::BUYER[$e->event_type] ?? null;
        $on = $code ? array_keys(array_filter(['email' => Settings::get("notify_buyer.$code"), 'sms' => Settings::get("notify_sms.$code"), 'whatsapp' => Settings::get("notify_whatsapp.$code")])) : [];
        if ($on && ($s = Shipment::find($e->payload['shipment_id'] ?? null)) && ! $s->is_test) {
            foreach ($on as $channel) {
                self::buyer($s, $code, ['reason' => str_replace('_', ' ', $e->payload['reason'] ?? '')], $channel);
            }
        }
    }

    private const PROVIDER = ['sms' => 'msg91', 'whatsapp' => 'whatsapp_cloud', 'email' => 'smtp'];

    public static function account(string $channel): ?IntegrationAccount
    {
        return isset(self::PROVIDER[$channel]) ? Registry::active(self::PROVIDER[$channel]) : null;
    }

    /** What the provider says later: sent, delivered, read or failed. A late "sent" never replaces "read". */
    public static function delivered(array $updates): int
    {
        $n = 0;
        $rank = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];
        foreach ($updates as $u) {
            $x = Notification::where('provider_message_id', $u['message_id'])->first();
            if ($x && ($rank[$u['status']] ?? -1) > ($rank[$x->status] ?? 9)) {
                $x->update(['status' => $u['status'], 'error' => $u['error']]);
                $n++;
            }
        }

        return $n;
    }

    public static function team(array $roles, string $title, string $link, ?string $body = null): void
    {
        $members = Membership::where('status', 'active')->whereIn('id', MembershipRole::whereIn('role_id', Role::whereIn('code', $roles)->select('id'))->select('membership_id'))->pluck('user_id');
        foreach ($members as $u) {
            Notification::create(['user_id' => $u, 'channel' => 'in_app', 'purpose' => 'service', 'status' => 'sent', 'title' => $title, 'link' => $link, 'body' => $body ? mb_substr($body, 0, 500) : null]);
        }
    }

    /** Whether this server itself can send email. A company can also connect its own mail server. */
    public static function emailConnected(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', null], true);
    }

    public static function buyer(Shipment $s, string $code, array $extra = [], string $channel = 'email'): Notification
    {
        return self::write($s->order()->with('orderAddresses')->first(), $code, $extra + ['courier' => $s->courierService?->name, 'tracking_url' => Tracker::publicUrl($s),
            'cod_line' => $s->cod_amount_minor ? 'Please keep '.number_format($s->cod_amount_minor / 100, 2).' '.$s->currency.' ready.' : ''], $channel, $s);
    }

    /** A message about an order before it has a parcel. */
    public static function order(Order $o, string $code, array $extra, string $channel): Notification
    {
        return self::write($o->load('orderAddresses'), $code, $extra + ['amount' => ($o->currency === 'INR' ? 'Rs ' : $o->currency.' ').number_format($o->cod_amount_minor / 100, 2)], $channel);
    }

    private static function write(Order $order, string $code, array $extra, string $channel, ?Shipment $s = null): Notification
    {
        $customer = $order->customer_id ? Customer::find($order->customer_id) : null;
        $find = fn () => NotificationTemplate::where('code', $code)->where('channel', $channel)->first();
        $t = $find() ?? tap(null, fn () => Templates::seed()) ?? $find();
        $address = $order->orderAddresses->firstWhere('type', 'shipping');
        $data = $extra + ['order_number' => $order->order_number, 'name' => $address?->name, 'brand' => Tenant::find(Tenancy::require())->name];
        $email = $channel === 'email';
        $to = $email ? $customer?->email : $customer?->phone_e164;
        $problem = match (true) {
            $email && ! self::account('email') && ! self::emailConnected() => 'Email is not connected. Add it in Settings, under API and connections.',
            ! $email && ! self::account($channel) => ($channel === 'sms' ? 'SMS' : 'WhatsApp').' is not connected. Add it in Settings, under API and connections.',
            ! $to => $email ? 'The buyer has no email address.' : 'The buyer has no phone number.',
            ! $t || $t->status !== 'approved' || (! $email && ! $t->provider_template_id) => 'There is no approved template.',
            default => null,
        };
        $n = Notification::create(['template_id' => $t?->id, 'customer_id' => $customer?->id, 'shipment_id' => $s?->id, 'order_id' => $order->id, 'channel' => $channel, 'purpose' => 'transactional', 'status' => $problem ? 'suppressed' : 'queued', 'error' => $problem,
            'recipient' => $to, 'title' => $t?->subject ? Templates::fill($t->subject, $data) : $code, 'body' => $t ? Templates::fill($t->body, $data) : null,
            'data' => $t && ! $email ? array_combine($w = Templates::words($t->body), array_map(fn ($k) => (string) ($data[$k] ?? ''), $w)) : null]);
        if (! $problem) {
            $email ? SendEmail::dispatch($n->id) : SendText::dispatch($n->id);
        }

        return $n;
    }
}
