<?php

namespace App\Modules\Prepaid;

use App\Models\PrepaidRecharge;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

final class Recharges
{
    public static function start(int $amount): PrepaidRecharge
    {
        $r = Rules::get();
        if (! $r['enabled']) {
            throw Problem::conflict('wallet_off', 'The wallet is not switched on yet.');
        }
        if (! Razorpay::keys()) {
            throw Problem::conflict('payment_off', 'Online payment is not connected yet.');
        }
        if ($amount < $r['min_recharge_minor']) {
            throw Problem::invalid('amount_minor', 'The smallest recharge is '.Prepaid::rupees($r['min_recharge_minor']).'.');
        }
        $x = PrepaidRecharge::create(['number' => Sequence::number('RCH'), 'amount_minor' => $amount, 'created_by' => Actor::current()->userId()]);
        try {
            $x->update(['provider_order_id' => Razorpay::order($amount, $x->number)]);
        } catch (Problem $e) {
            $x->update(['status' => 'failed', 'error' => $e->getMessage()]);
            throw $e;
        }
        Audit::log('wallet.recharge_started', $x, null, ['amount_minor' => $amount]);

        return $x;
    }

    /** Asks Razorpay itself. What the browser or a webhook says only leads here. */
    public static function settle(PrepaidRecharge $x): PrepaidRecharge
    {
        if ($x->status !== 'created' || ! $x->provider_order_id) {
            return $x;
        }
        $x->update(['checked_at' => now()]);
        if ($payment = Razorpay::captured($x->provider_order_id, $x->amount_minor)) {
            DB::transaction(function () use ($x, $payment) {
                $x = PrepaidRecharge::where('id', $x->id)->lockForUpdate()->firstOrFail();
                if ($x->status === 'created') {
                    $x->update(['status' => 'paid', 'provider_payment_id' => $payment, 'paid_at' => now()]);
                    Prepaid::post("recharge:{$x->id}", 'recharge', $x->amount_minor, ['recharge_id' => $x->id, 'memo' => "{$x->number}, $payment"]);
                    Audit::log('wallet.recharged', $x, null, ['amount_minor' => $x->amount_minor, 'payment' => $payment]);
                }
            });
        }

        return $x->refresh();
    }

    /** The buyer closed the page, or a webhook got lost: look again, less and less often, for three days. */
    public static function watch(): void
    {
        foreach (PrepaidRecharge::where('status', 'created')->where('created_at', '>', now()->subDays(3))->whereRaw("coalesce(checked_at, created_at) < now() - greatest(interval '3 minutes', (coalesce(checked_at, created_at) - created_at) / 2)")->oldest()->limit(20)->get() as $x) {
            try {
                self::settle($x);
            } catch (Problem) {
                return; // Razorpay is away or switched off: the next round tries again.
            }
        }
    }
}
