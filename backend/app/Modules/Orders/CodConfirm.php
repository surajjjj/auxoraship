<?php

namespace App\Modules\Orders;

use App\Models\AiPrediction;
use App\Models\CodConfirmation;
use App\Models\Notification;
use App\Models\Order;
use App\Modules\Events\Outbox;
use App\Modules\Notifications\Notifier;
use App\Support\Problem;
use App\Support\PublicLink;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Asks the buyer of a cash order whether they still want it. The order waits on hold until the buyer, or a person in the
 * company after a phone call, says yes. Opening the link changes nothing; only pressing a button does.
 */
final class CodConfirm
{
    public const REASON = 'Waiting for the buyer to confirm cash on delivery';

    private const SOURCE = 'cod confirmation';

    /** Called for each new order, before the automation rules run. */
    public static function consider(Order $o): void
    {
        $mode = Settings::get('cod_confirm.mode');
        if ($mode === 'off' || $o->cod_amount_minor <= 0 || ! in_array($o->status, ['new', 'ready'], true) || $o->cod_amount_minor < (int) Settings::get('cod_confirm.min_minor')) {
            return;
        }
        $risk = (float) AiPrediction::where('subject_id', $o->id)->where('type', 'rto_risk')->orderByDesc('created_at')->value('score');
        if ($mode === 'risky' && $risk < (float) Settings::get('risky_cod_score')) {
            return;
        }
        self::ask($o);
    }

    /** The amount changed after the buyer said yes: a yes to 500 rupees is not a yes to 900. */
    public static function changed(Order $o): void
    {
        $c = CodConfirmation::where('order_id', $o->id)->first();
        if (! $c || $c->status !== 'confirmed' || $o->cod_amount_minor <= $c->amount_minor || ! in_array($o->status, ['new', 'ready'], true)) {
            return;
        }
        self::ask($o);
    }

    private static function ask(Order $o): void
    {
        DB::transaction(function () use ($o) {
            CodConfirmation::updateOrCreate(['order_id' => $o->id], ['status' => 'waiting', 'amount_minor' => $o->cod_amount_minor, 'sent_count' => 0, 'last_sent_at' => null, 'expires_at' => now()->addHours((int) Settings::get('cod_confirm.hours')), 'answered_at' => null, 'answered_by' => null]);
            OrderService::hold($o, self::REASON, self::SOURCE);
            self::send($o);
        });
    }

    /** @return list<Notification> */
    public static function send(Order $o): array
    {
        $c = CodConfirmation::where('order_id', $o->id)->where('status', 'waiting')->first() ?? throw Problem::conflict('not_waiting', 'This order does not wait for an answer.');
        $ways = array_keys(array_filter(['email' => Settings::get('notify_buyer.cod_confirm'), 'sms' => Settings::get('notify_sms.cod_confirm'), 'whatsapp' => Settings::get('notify_whatsapp.cod_confirm')]));
        $out = array_map(fn ($w) => Notifier::order($o, 'cod_confirm', ['confirm_url' => self::url($o)], $w), $ways);
        if (array_filter($out, fn ($n) => $n->status === 'queued')) {
            $c->update(['sent_count' => $c->sent_count + 1, 'last_sent_at' => now()]);
        }

        return $out;
    }

    public static function url(Order $o): string
    {
        return rtrim(config('auxoraship.panel_url'), '/').'/confirm/'.PublicLink::token('cod', $o->id);
    }

    public static function answer(Order $o, bool $yes, string $by): void
    {
        DB::transaction(function () use ($o, $yes, $by) {
            $c = CodConfirmation::where('order_id', $o->id)->lockForUpdate()->first();
            // A late yes still counts as long as the order waits.
            if (! $c || ! in_array($c->status, ['waiting', 'no_answer'], true) || $o->refresh()->status !== 'on_hold') {
                throw Problem::conflict('already_answered', $o->status === 'cancelled' ? 'This order is already cancelled.' : 'This order needs no answer any more.');
            }
            $c->update(['status' => $yes ? 'confirmed' : 'declined', 'amount_minor' => $o->cod_amount_minor, 'answered_at' => now(), 'answered_by' => $by]);
            if ($yes) {
                OrderService::release($o, $by === 'buyer' ? 'buyer' : 'panel');
            } else {
                OrderService::cancel($o, $by === 'buyer' ? 'The buyer cancelled when asked to confirm' : 'The buyer said no on the phone', $by === 'buyer' ? 'buyer' : 'panel');
            }
            Outbox::emit($yes ? 'order.cod_confirmed' : 'order.cod_declined', $o, OrderView::event($o) + ['answered_by' => $by]);
        });
    }

    /** A person released or cancelled the order without an answer. */
    public static function close(Order $o): void
    {
        CodConfirmation::where('order_id', $o->id)->whereIn('status', ['waiting', 'no_answer'])->update(['status' => 'closed']);
    }

    /** Every hour: one reminder after half of the time, and the end of the wait. */
    public static function watch(): void
    {
        foreach (CodConfirmation::where('status', 'waiting')->lazyById(200) as $c) {
            $o = Order::find($c->order_id);
            if (! $o || $o->status !== 'on_hold') {
                $c->update(['status' => 'closed']);
            } elseif ($c->expires_at->isPast()) {
                DB::transaction(function () use ($c, $o) {
                    $c->update(['status' => 'no_answer']);
                    if (Settings::get('cod_confirm.no_answer') === 'cancel') {
                        OrderService::cancel($o, 'The buyer did not confirm cash on delivery in time', self::SOURCE);
                        CodConfirmation::where('id', $c->id)->update(['status' => 'no_answer']);
                    } else {
                        Notifier::team(['owner', 'admin', 'operations'], "No answer for COD order {$o->order_number}. Call the buyer.", "/orders?id={$o->id}");
                    }
                });
            } elseif ($c->sent_count === 1 && $c->last_sent_at->addSeconds((int) ($c->last_sent_at->diffInSeconds($c->expires_at, true) / 2))->isPast()) {
                self::send($o);
            }
        }
    }

    public static function present(Order $o): ?array
    {
        $c = CodConfirmation::where('order_id', $o->id)->first();

        return $c ? $c->only('status', 'amount_minor', 'sent_count', 'last_sent_at', 'expires_at', 'answered_at', 'answered_by') + ['url' => in_array($c->status, ['waiting', 'no_answer'], true) && $o->status === 'on_hold' ? self::url($o) : null,
            'messages' => Notification::where('order_id', $o->id)->orderByDesc('created_at')->limit(6)->get()->map(fn ($n) => $n->only('channel', 'status', 'error', 'created_at'))] : null;
    }
}
